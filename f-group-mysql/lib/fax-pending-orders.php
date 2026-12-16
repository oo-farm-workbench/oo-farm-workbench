<?php
declare(strict_types=1);

require_once __DIR__ . '/fax-review-store.php';

function faxOrderSchemaReady(PDO $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME = 'fax_order_links'")->fetchColumn() === 1;
}

function faxOrderLink(PDO $db, string $id): ?array
{
    $statement = $db->prepare("SELECT l.order_id, l.fax_id, o.source_id, o.status,
        d.sha256, l.review_revision_no, r.source_attempt_no, r.source_type, a.run_id AS ai_run_id, a.provider, l.creator_label, l.created_at
        FROM fax_order_links l JOIN fax_documents d USING (fax_id) JOIN orders o ON o.order_id = l.order_id
        JOIN fax_review_revisions r ON r.fax_id = l.fax_id AND r.revision_no = l.review_revision_no
        LEFT JOIN fax_extraction_runs a ON a.fax_id = r.fax_id AND a.attempt_no = r.source_attempt_no
        WHERE l.fax_id = ?");
    $statement->execute([$id]);
    $link = $statement->fetch();
    return $link ? $link + ['creator_identity' => 'self_reported'] : null;
}

function faxOrderQueues(PDO $db): array
{
    $rows = $db->query("SELECT d.fax_id, d.original_name, d.sha256, o.received_date, o.order_id, o.source_id, o.customer_id,
        o.delivery_date, o.status, l.review_revision_no, r.source_attempt_no, r.source_type, a.run_id AS ai_run_id,
        l.creator_label, l.created_at, r.draft_json, item.line_no, item.sku_id, item.quantity, item.quantity_kg,
        p.name, a.provider
        FROM fax_order_links l JOIN fax_documents d USING (fax_id)
        JOIN orders o ON o.order_id = l.order_id
        JOIN fax_review_revisions r ON r.fax_id = l.fax_id AND r.revision_no = l.review_revision_no
        LEFT JOIN fax_extraction_runs a ON a.fax_id = r.fax_id AND a.attempt_no = r.source_attempt_no
        JOIN order_lines item ON item.order_id = o.order_id JOIN products p USING (sku_id)
        WHERE o.status IN ('pending', 'reserved') AND o.channel = 'FAX'
        ORDER BY l.created_at DESC, o.order_id, item.line_no")->fetchAll();
    $grouped = [];
    $drafts = [];
    foreach ($rows as $row) {
        $id = $row['order_id'];
        if (!isset($grouped[$id])) {
            $grouped[$id] = array_intersect_key($row, array_flip([
                'fax_id', 'original_name', 'sha256', 'received_date', 'order_id', 'source_id', 'customer_id', 'delivery_date',
                'status', 'review_revision_no', 'source_attempt_no', 'source_type', 'ai_run_id', 'provider', 'creator_label', 'created_at',
            ])) + ['creator_identity' => 'self_reported', 'lines' => [], 'total_grams' => 0];
            $drafts[$id] = json_decode($row['draft_json'], true, 64, JSON_THROW_ON_ERROR)['draft'];
            $grouped[$id]['order_date'] = $drafts[$id]['order_date'];
            $grouped[$id]['notes'] = $drafts[$id]['notes'];
        }
        $line = $drafts[$id]['lines'][(int)$row['line_no'] - 1];
        $grouped[$id]['lines'][] = array_intersect_key($row, array_flip([
            'line_no', 'sku_id', 'quantity', 'quantity_kg', 'name',
        ])) + ['specification' => $line['package_spec'], 'source_unit' => $line['unit']];
        $grouped[$id]['total_grams'] += (int)round((float)$row['quantity_kg'] * 1000);
    }
    return array_values($grouped);
}

function faxLatestOrderReview(PDO $db, string $id): ?array
{
    $statement = $db->prepare('SELECT * FROM fax_review_revisions WHERE fax_id = ? ORDER BY revision_no DESC LIMIT 1');
    $statement->execute([$id]);
    return $statement->fetch() ?: null;
}

function faxOrderCheck(PDO $db, string $id, ?array $row, bool $lockCatalog = false): array
{
    if (!$row) {
        return ['reason' => 'review_not_ready'];
    }
    if ($row['review_status'] !== 'ready') {
        return ['reason' => 'review_not_ready', 'issues' => faxReviewSnapshot($row)['issues']];
    }
    if ($row['source_type'] === 'AI') {
        $recent = $db->prepare('SELECT status, started_at FROM fax_extraction_runs WHERE fax_id = ? ORDER BY attempt_no DESC LIMIT 1');
        $recent->execute([$id]);
        $latestAttempt = $recent->fetch();
        if ($latestAttempt && $latestAttempt['status'] === 'processing'
            && time() - strtotime($latestAttempt['started_at'] . ' UTC') < FAX_ATTEMPT_LEASE_SECONDS) {
            return ['reason' => 'review_source_processing'];
        }
        $latest = $db->prepare("SELECT MAX(attempt_no) FROM fax_extraction_runs WHERE fax_id = ? AND status = 'completed'");
        $latest->execute([$id]);
        if ((int)$latest->fetchColumn() !== (int)$row['source_attempt_no']) {
            return ['reason' => 'review_source_outdated'];
        }
    }

    $snapshot = json_decode($row['draft_json'], false, 64, JSON_THROW_ON_ERROR);
    if (!is_string($snapshot->catalog_signature ?? null)) {
        return ['reason' => 'review_signature_missing'];
    }
    $attempt = $row['source_type'] === 'MANUAL' ? null : (int)$row['source_attempt_no'];
    $catalog = faxMasterCatalog($db, $lockCatalog);
    $verified = faxReviewCheckSource($db, $id, $attempt, $snapshot->draft, $catalog);
    if (!hash_equals($snapshot->catalog_signature, faxReviewCatalogSignature($verified['draft'], $catalog))) {
        return ['reason' => 'review_master_changed'];
    }
    if (!$verified['ready']) {
        return ['reason' => 'review_not_ready', 'issues' => $verified['issues']];
    }

    return ['reason' => null, 'draft' => $verified['draft']];
}

function faxOrderState(PDO $db, string $id): array
{
    faxDocument($db, $id);
    $migrationReady = faxOrderSchemaReady($db);
    $linked = $migrationReady ? faxOrderLink($db, $id) : null;
    if ($linked) {
        return ['order' => $linked, 'enabled' => false, 'reason' => 'order_exists'];
    }
    $row = faxLatestOrderReview($db, $id);
    $check = faxOrderCheck($db, $id, $row);
    return [
        'order' => null,
        'enabled' => $migrationReady && $check['reason'] === null,
        'reason' => $check['reason'] ?? ($migrationReady ? null : 'order_migration_required'),
        'migration_ready' => $migrationReady,
        'issues' => $check['issues'] ?? [],
        'revision' => isset($row['revision_no']) ? (int)$row['revision_no'] : null,
    ];
}

function faxCreatePendingOrder(PDO $db, string $id, int $revision, string $creator): array
{
    $db->beginTransaction();
    try {
        $document = faxDocument($db, $id, true);
        $existing = faxOrderLink($db, $id);
        if ($existing) {
            $db->commit();
            return ['order' => $existing, 'created' => false];
        }
        if ($document['order_id'] !== null) {
            throw new FaxException('order_link_conflict', 409, 'document_linked');
        }
        $review = faxLatestOrderReview($db, $id);
        if ($review && (int)$review['revision_no'] !== $revision) {
            throw new FaxException('review_version_conflict', 409);
        }
        $verified = faxOrderCheck($db, $id, $review, true);
        if ($verified['reason'] !== null) {
            throw new FaxException($verified['reason'], 409);
        }
        if ($creator === '') {
            throw new FaxException('order_creator_required', 422);
        }

        $draft = $verified['draft'];
        $sourceId = $document['source_id'];
        if ($sourceId !== 'SRC-FAX-' . $id) {
            throw new FaxException('order_link_conflict', 409, 'source_id_mismatch');
        }
        $orderId = 'ORD-' . $sourceId;
        $received = new DateTimeImmutable($document['received_at'], new DateTimeZone('UTC'));
        $receivedDate = $received->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d');

        $insert = $db->prepare("INSERT INTO orders
            (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
            VALUES (?, ?, ?, 'FAX', ?, 'pending', ?)");
        $insert->execute([$orderId, $sourceId, $draft['customer_id'], $receivedDate, $draft['delivery_date']]);

        $insertLine = $db->prepare('INSERT INTO order_lines (order_id, line_no, sku_id, quantity, quantity_kg) VALUES (?, ?, ?, ?, ?)');
        foreach ($draft['lines'] as $index => $line) {
            $insertLine->execute([$orderId, $index + 1, $line['sku_id'], $line['quantity'], $line['required_weight_kg']]);
        }

        $audit = $db->prepare('INSERT INTO fax_order_links (fax_id, order_id, review_revision_no, creator_label) VALUES (?, ?, ?, ?)');
        $audit->execute([$id, $orderId, $revision, $creator]);
        $associate = $db->prepare('UPDATE fax_documents SET order_id = ? WHERE fax_id = ? AND order_id IS NULL');
        $associate->execute([$orderId, $id]);
        if ($associate->rowCount() !== 1) {
            throw new FaxException('order_link_conflict', 409, 'document_link_failed');
        }

        $linked = faxOrderLink($db, $id);
        if ($linked === null) {
            throw new FaxException('order_link_conflict', 409, 'link_missing');
        }
        $db->commit();
        return ['order' => $linked, 'created' => true];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
