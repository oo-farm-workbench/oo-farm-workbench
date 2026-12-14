<?php
declare(strict_types=1);
// LINE 圖片／檔案 → 傳真文件：從 line_file_jobs 取出工作 → 向 LINE 下載 → 檢查格式（PDF、JPG、PNG）
// → faxStoreDocument() 寫入 fax_documents 並存進 MinIO（fax/<sha256>）。
// 只保存原件，不會自動送 AI 辨識；工作台「已保存的傳真」清單選取後按「開始 AI 辨識」。
// downloadLineContent()、LineContentNotReady 定義在 process-line-audio.php（同一個 worker 行程）。
require_once WORKBENCH_ROOT . '/lib/fax-recognition.php';

const LINE_FILE_MAX_ATTEMPTS = 5;

function lineFileQueueReady(PDO $db): bool {
    return (bool)$db->query("SELECT COUNT(*) = 2 FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name IN ('line_file_jobs', 'fax_documents')")->fetchColumn();
}

/** 工作台清單上顯示的名稱：LINE · 原檔名，圖片沒有檔名就用收到的時間。 */
function lineFileDisplayName(array $job, string $mime): string {
    $time = (new DateTimeImmutable($job['received_at']))->format('m-d H:i'); // 不能有 /：faxStoreDocument 會取 basename
    if ($job['file_name'] !== null && $job['file_name'] !== '') return 'LINE · ' . $job['file_name'];
    return 'LINE 圖片 ' . $time . ($mime === 'image/png' ? '.png' : '.jpg');
}

function claimLineFileJob(PDO $db): ?array {
    $db->beginTransaction();
    $job = $db->query("SELECT * FROM line_file_jobs
        WHERE (status IN ('queued','retry') AND next_attempt_at <= NOW())
           OR (status = 'processing' AND locked_at < NOW() - INTERVAL 10 MINUTE)
        ORDER BY received_at, message_id LIMIT 1 FOR UPDATE SKIP LOCKED")->fetch();
    if (!$job) { $db->commit(); return null; }
    $db->prepare("UPDATE line_file_jobs SET status = 'processing', attempts = attempts + 1, locked_at = NOW()
        WHERE message_id = ?")->execute([$job['message_id']]);
    $db->commit();
    $job['attempts'] = (int)$job['attempts'] + 1;
    return $job;
}

function finishLineFileJob(PDO $db, array $job, string $status, ?string $error = null, ?string $faxId = null): void {
    $delay = min(3600, 30 * 2 ** max(0, $job['attempts'] - 1));
    $db->prepare("UPDATE line_file_jobs SET status = ?, last_error = ?, fax_id = COALESCE(?, fax_id), locked_at = NULL,
            next_attempt_at = NOW() + INTERVAL ? SECOND
        WHERE message_id = ? AND status = 'processing'")
        ->execute([$status, $error === null ? null : mb_substr($error, 0, 300), $faxId, $delay, $job['message_id']]);
}

/** FaxException 原因碼轉成工作台看得懂的訊息。 */
function lineFileError(FaxException $e): string {
    return match ($e->reason) {
        'unsupported_file' => '不是 PDF、JPG 或 PNG，未保存。',
        'invalid_file' => '檔案損毀或格式不完整，未保存。',
        'encrypted_pdf' => 'PDF 有加密，未保存。',
        'file_too_large' => '檔案超過 8 MB，未保存。',
        default => '傳真保存失敗（' . $e->reason . '）。',
    };
}

function processLineFileJob(PDO $db, array $job): string {
    $label = $job['kind'] === 'image' ? '圖片' : '檔案';
    try {
        $file = downloadLineContent($job['message_id'], $label);
        try {
            $bytes = stream_get_contents($file, FarmAiClient::MAX_FILE_BYTES + 1, 0);
        } finally {
            fclose($file);
        }
        if (!is_string($bytes)) throw new RuntimeException('Cannot read downloaded content');
        $current = $db->prepare('SELECT status FROM line_file_jobs WHERE message_id = ?');
        $current->execute([$job['message_id']]);
        if ($current->fetchColumn() !== 'processing') return 'skipped'; // 下載期間被客戶收回
        $mime = faxFileType($bytes);
        // fax_documents.received_at 是 UTC；line_file_jobs.received_at 是台北時間。
        $receivedUtc = (new DateTimeImmutable($job['received_at'], new DateTimeZone('Asia/Taipei')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $stored = faxStoreDocument($db, $bytes, lineFileDisplayName($job, $mime), $receivedUtc);
        finishLineFileJob($db, $job, 'done', $stored['duplicate'] ? '同一份檔案先前已保存過。' : null, $stored['id']);
        return 'done';
    } catch (FaxException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $retry = in_array($e->reason, ['storage_unavailable', 'migration_required'], true);
        $status = $retry && $job['attempts'] < LINE_FILE_MAX_ATTEMPTS ? 'retry' : 'failed';
        finishLineFileJob($db, $job, $status, lineFileError($e));
        return $status;
    } catch (LineContentNotReady | ObjectStorageException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $status = $job['attempts'] >= LINE_FILE_MAX_ATTEMPTS ? 'failed' : 'retry';
        finishLineFileJob($db, $job, $status, $e->getMessage());
        return $status;
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        finishLineFileJob($db, $job, 'failed', $e->getMessage());
        return 'failed';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $status = $job['attempts'] >= LINE_FILE_MAX_ATTEMPTS ? 'failed' : 'retry';
        finishLineFileJob($db, $job, $status, '系統錯誤（' . get_class($e) . '）');
        return $status;
    }
}

function runLineFileQueue(PDO $db): int {
    if (!lineFileQueueReady($db)) return 0;
    $count = 0;
    while ($job = claimLineFileJob($db)) {
        $result = processLineFileJob($db, $job);
        echo json_encode(['message_id'=>$job['message_id'], 'kind'=>$job['kind'], 'result'=>$result],
            JSON_UNESCAPED_UNICODE) . PHP_EOL;
        $count++;
    }
    return $count;
}
