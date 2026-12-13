<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/f-group-mysql/public/workbench-bootstrap.php';
require_once dirname(__DIR__) . '/f-group-mysql/lib/fax-recognition.php';

function replayLocalFile(string $directory, string $name): string
{
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $name)) {
        throw new RuntimeException('invalid_fixture_path');
    }
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    $resolved = realpath($path);
    if ($resolved === false || is_link($path) || !is_file($resolved) || dirname($resolved) !== $directory) {
        throw new RuntimeException('invalid_fixture_path');
    }
    return $resolved;
}

function replayTimestamp(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) {
        throw new RuntimeException('invalid_source_timestamp');
    }
    $utc = new DateTimeZone('UTC');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, $utc);
    if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $value) {
        throw new RuntimeException('invalid_source_timestamp');
    }
    return $date->format('Y-m-d H:i:s');
}

try {
    if (PHP_SAPI !== 'cli' || getenv('OO_FARM_FAX_REPLAY') !== '1' || $argc !== 2) {
        throw new RuntimeException('replay_test_mode_required');
    }
    $db = connectFarmDatabase();
    faxRequireIntegration($db);
    faxRequireSchema($db);
    $directory = farmAiPrivatePath(dirname(farmAiConfigPath()) . '/replay');
    $file = replayLocalFile($directory, $argv[1]);
    $lock = fopen($file, 'rb');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('replay_lock_failed');
    }
    try {
        $raw = stream_get_contents($lock, 524289);
        if ($raw === false || strlen($raw) > 524288) {
            throw new RuntimeException('invalid_manifest');
        }
        $fixture = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        $provider = match ($fixture->kind ?? null) {
            'synthetic' => 'offline_synthetic',
            'historical' => 'offline_replay',
            default => throw new RuntimeException('invalid_replay_kind'),
        };
        $source = $fixture->source ?? null;
        if (!($source instanceof stdClass)
            || !is_string($source->document_id ?? null) || $source->document_id === ''
            || !is_string($source->run_id ?? null) || $source->run_id === ''
            || !is_string($source->environment ?? null) || $source->environment === ''
            || ($provider === 'offline_replay' && ($fixture->approved ?? null) !== true)) {
            throw new RuntimeException('source_provenance_required');
        }
        $original = replayLocalFile($directory, $fixture->file ?? '');
        $bytes = file_get_contents($original, false, null, 0, FarmAiClient::MAX_FILE_BYTES + 1);
        if ($bytes === false || !hash_equals($fixture->sha256 ?? '', hash('sha256', $bytes))) {
            throw new RuntimeException('fixture_digest_mismatch');
        }
        $receivedAt = replayTimestamp($source->received_at ?? null);
        $startedAt = replayTimestamp($source->started_at ?? null);
        $finishedAt = replayTimestamp($source->finished_at ?? null);
        $attempt = $source->attempt ?? null;
        $schemaVersion = $source->schema_version ?? FAX_SCHEMA_VERSION;
        if (!is_int($attempt) || $attempt < 1 || $attempt > 2147483647 || $receivedAt > $startedAt
            || $startedAt > $finishedAt || !is_string($schemaVersion) || strlen($schemaVersion) > 24) {
            throw new RuntimeException('invalid_run_metadata');
        }
        $result = $fixture->result ?? null;
        faxCheckResult($result, faxSchema($schemaVersion));
        $resultJson = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $receiptPath = $directory . DIRECTORY_SEPARATOR . $argv[1] . '.receipt.json';
        $manifestHash = hash('sha256', $raw);
        $existingReceipt = null;
        if (is_file($receiptPath)) {
            $existingReceipt = json_decode(file_get_contents($receiptPath), true, 32, JSON_THROW_ON_ERROR);
            if (($existingReceipt['manifest_sha256'] ?? null) !== $manifestHash) {
                throw new RuntimeException('source_manifest_changed');
            }
        }
        $prefix = $provider === 'offline_synthetic' ? '[Synthetic] ' : '[Historical replay] ';
        $fileResult = faxStoreDocument($db, $bytes, $prefix . ($fixture->name ?? $fixture->file), $receivedAt);
        $id = $fileResult['id'];
        $db->beginTransaction();
        try {
            $document = faxDocument($db, $id, true);
            if ($document['received_at'] !== $receivedAt) {
                throw new RuntimeException('document_provenance_conflict');
            }
            $query = $db->prepare('SELECT * FROM fax_extraction_runs WHERE fax_id = ? AND attempt_no = ?');
            $query->execute([$id, $attempt]);
            $previous = $query->fetch();
            if ($previous) {
                if ($previous['provider'] !== $provider || $previous['result_json'] !== $resultJson
                    || $previous['schema_version'] !== $schemaVersion || $previous['status'] !== 'completed'
                    || $previous['started_at'] !== $startedAt || $previous['finished_at'] !== $finishedAt
                    || $previous['model'] !== 'offline-' . substr($manifestHash, 0, 40)) {
                    throw new RuntimeException('fixture_attempt_conflict');
                }
                $runId = (string)$previous['run_id'];
            } else {
                $insert = $db->prepare("INSERT INTO fax_extraction_runs
                    (fax_id, attempt_no, provider, model, prompt_version, schema_version, status,
                    result_json, started_at, finished_at) VALUES (?, ?, ?, ?, 'offline', ?, 'completed', ?, ?, ?)");
                $insert->execute([$id, $attempt, $provider, 'offline-' . substr($manifestHash, 0, 40),
                    $schemaVersion, $resultJson, $startedAt, $finishedAt]);
                $runId = $db->lastInsertId();
            }
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        $receipt = [
            'manifest_sha256' => $manifestHash, 'kind' => $fixture->kind,
            'document_sha256' => hash('sha256', $bytes), 'source' => $source,
            'target' => ['database' => 'oo_farm_integration', 'fax_id' => $id, 'run_id' => $runId, 'attempt' => $attempt],
            'imported_at' => $existingReceipt['imported_at'] ?? gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if (!$existingReceipt) {
            $encoded = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($receiptPath, $encoded . PHP_EOL, LOCK_EX) === false) {
                throw new RuntimeException('receipt_write_failed');
            }
        }
        echo json_encode($receipt, JSON_THROW_ON_ERROR) . PHP_EOL;
    } finally {
        fclose($lock);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Offline replay failed (' . get_class($error) . ").\n");
    exit(1);
}
