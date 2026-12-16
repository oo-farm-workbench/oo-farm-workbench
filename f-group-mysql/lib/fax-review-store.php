<?php
declare(strict_types=1);

function faxReviewRevision(array $row): array
{
    return [
        'revision' => (int)$row['revision_no'],
        'source_attempt' => $row['source_attempt_no'] === null ? null : (int)$row['source_attempt_no'],
        'source_type' => $row['source_type'],
        'editor_label' => $row['editor_label'],
        'editor_identity' => 'self_reported',
        'reason' => $row['change_reason'],
        'ready' => $row['review_status'] === 'ready',
        'saved_at' => str_replace(' ', 'T', $row['reviewed_at']) . 'Z',
    ];
}

function faxReviewSnapshot(array $row): array
{
    $snapshot = json_decode($row['draft_json'], true, 64, JSON_THROW_ON_ERROR);
    return faxReviewRevision($row) + ['date_bounds' => $snapshot['date_bounds'], 'draft' => $snapshot['draft'], 'issues' => $snapshot['issues']];
}

function faxReviewHistory(PDO $db, string $id): array
{
    faxDocument($db, $id);
    $history = $db->prepare('SELECT revision_no, source_attempt_no, source_type, editor_label, change_reason, review_status, reviewed_at
        FROM fax_review_revisions WHERE fax_id = ? ORDER BY revision_no DESC');
    $history->execute([$id]);
    $entries = array_map('faxReviewRevision', $history->fetchAll());
    return [
        'revisions' => $entries,
        'latest' => $entries === [] ? null : faxReviewVersion($db, $id, $entries[0]['revision']),
    ];
}

function faxReviewVersion(PDO $db, string $id, int $revision): array
{
    faxDocument($db, $id);
    $lookup = $db->prepare('SELECT * FROM fax_review_revisions WHERE fax_id = ? AND revision_no = ?');
    $lookup->execute([$id, $revision]);
    $row = $lookup->fetch();
    if (!$row) {
        throw new FaxException('review_version_missing', 404);
    }
    return faxReviewSnapshot($row);
}

function faxReviewCatalogSignature(array $draft, array $catalog): string
{
    [$customers, $products] = $catalog;
    $customers = array_column($customers, null, 'customer_id');
    $products = array_column($products, null, 'sku_id');
    $customer = $customers[$draft['customer_id']] ?? [];
    $bySku = [];
    foreach ($draft['lines'] as $line) {
        $sku = $line['sku_id'];
        $product = $products[$sku] ?? [];
        $bySku[$sku] = array_intersect_key($product, array_flip([
            'sku_id', 'name', 'specification', 'source_unit', 'conversion_mode', 'kg_per_unit',
        ]));
    }
    ksort($bySku);
    return hash('sha256', json_encode([$customer['customer_id'] ?? null, $customer['display_name'] ?? null, $bySku], JSON_THROW_ON_ERROR));
}

function faxReviewCheckDraft(PDO $db, array $reviewRun, stdClass $draft, ?array $catalog = null): array
{
    $extracted = json_decode($reviewRun['result_json'], false, 64, JSON_THROW_ON_ERROR);
    $validation = faxCheckResult($extracted, faxSchema($reviewRun['schema_version']));
    return faxReviewValidate($extracted, faxDisplayIssues($extracted->issues, $validation), $catalog ?? faxMasterCatalog($db), $draft,
        faxReviewDateBounds($reviewRun['received_at']));
}

function faxReviewCheckSource(PDO $db, string $id, ?int $attempt, stdClass $draft, ?array $catalog = null): array
{
    if ($attempt !== null) {
        return faxReviewCheckDraft($db, faxReviewRun($db, $id, $attempt), $draft, $catalog);
    }
    $document = faxDocument($db, $id);
    return faxReviewValidate(null, [], $catalog ?? faxMasterCatalog($db), $draft,
        faxReviewDateBounds($document['received_at']));
}

function faxReviewSave(PDO $db, string $id, ?int $attempt, stdClass $submission): array
{
    $requestId = $submission->request_id ?? null;
    $expected = $submission->expected_revision ?? null;
    $draft = $submission->draft ?? null;
    if (!is_string($requestId) || !preg_match('/^[a-f0-9]{32}$/D', $requestId)) {
        throw new FaxException('invalid_review', 422, 'request_id');
    }
    if (!is_int($expected) || $expected < 0 || $expected >= 4294967295) {
        throw new FaxException('invalid_review', 422, 'expected_revision');
    }
    if (!$draft instanceof stdClass) {
        throw new FaxException('invalid_review', 422, 'draft');
    }
    $requestHash = hash('sha256', json_encode([$attempt, $expected, $draft], JSON_THROW_ON_ERROR));

    $db->beginTransaction();
    try {
        faxDocument($db, $id, true);
        $replay = $db->prepare('SELECT * FROM fax_review_revisions WHERE fax_id = ? AND request_id = ?');
        $replay->execute([$id, $requestId]);
        $saved = $replay->fetch();
        if ($saved) {
            if (!hash_equals($saved['request_hash'], $requestHash)) {
                throw new FaxException('review_request_conflict', 409);
            }
            $db->commit();
            return faxReviewSnapshot($saved);
        }

        $latest = $db->prepare('SELECT COALESCE(MAX(revision_no), 0) FROM fax_review_revisions WHERE fax_id = ?');
        $latest->execute([$id]);
        if ((int)$latest->fetchColumn() !== $expected) {
            throw new FaxException('review_version_conflict', 409);
        }

        $catalog = faxMasterCatalog($db, true);
        $checked = faxReviewCheckSource($db, $id, $attempt, $draft, $catalog);
        if ($checked['draft']['operator'] === '') {
            throw new FaxException('review_operator_required', 422);
        }
        if (in_array('required_reason', array_column($checked['issues'], 'code'), true)) {
            throw new FaxException('review_reason_required', 422);
        }
        $revision = $expected + 1;
        $insert = $db->prepare('INSERT INTO fax_review_revisions
            (fax_id, revision_no, source_attempt_no, source_type, request_id, request_hash, editor_label, change_reason, review_status, draft_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([
            $id, $revision, $attempt, $attempt === null ? 'MANUAL' : 'AI', $requestId, $requestHash, $checked['draft']['operator'],
            $checked['draft']['reason'] !== '' ? $checked['draft']['reason'] : null,
            $checked['ready'] ? 'ready' : 'draft',
            json_encode(['draft' => $checked['draft'], 'issues' => $checked['issues'],
                'date_bounds' => $checked['date_bounds'],
                'catalog_signature' => $checked['ready'] ? faxReviewCatalogSignature($checked['draft'], $catalog) : null,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $snapshot = faxReviewVersion($db, $id, $revision);
        $db->commit();
        return $snapshot;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
