<?php
declare(strict_types=1);

require_once __DIR__ . '/fax-review-store.php';
require_once __DIR__ . '/order-numbers.php';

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
    if ($link && orderNumbersReady($db)) {
        // 對外訂單編號（lib/order-numbers.php），傳真核對畫面顯示用
        $number = $db->prepare('SELECT order_no FROM orders WHERE order_id = ?');
        $number->execute([$link['order_id']]);
        $link['order_no'] = $number->fetchColumn() ?: null;
    }
    return $link ? $link + ['creator_identity' => 'self_reported'] : null;
}

function faxOrderQueues(PDO $db): array
{
    $rows = $db->query("SELECT d.fax_id, d.original_name, d.sha256, d.mime_type, c.display_name AS fax_customer, o.received_date, o.order_id, o.source_id, o.customer_id,
        o.delivery_date, o.status, l.review_revision_no, r.source_attempt_no, r.source_type, a.run_id AS ai_run_id,
        l.creator_label, l.created_at, r.draft_json, item.line_no, item.sku_id, item.quantity, item.quantity_kg,
        p.name, a.provider
        FROM fax_order_links l JOIN fax_documents d USING (fax_id)
        JOIN orders o ON o.order_id = l.order_id
        LEFT JOIN customers c ON c.customer_id = o.customer_id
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
            $grouped[$id]['original_name'] = faxOrderDisplayName($row, $drafts[$id]['order_date']);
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
    $row = faxLatestOrderReview($db, $id);
    if ($linked) {
        if (!in_array($linked['status'], FAX_ORDER_RESUBMITTABLE, true) || !$row) {
            return ['order' => $linked, 'enabled' => false, 'reason' => 'order_exists'];
        }
        $latest = (int)$row['revision_no'];
        if ($latest > (int)$linked['review_revision_no']) {
            // 有比建單版本更新的核對版本：可重新送出（待覆核或已取消的訂單）。
            $check = faxOrderCheck($db, $id, $row);
            return ['order' => $linked, 'enabled' => $check['reason'] === null, 'resubmit' => true,
                'reason' => $check['reason'], 'issues' => $check['issues'] ?? [], 'revision' => $latest];
        }
        $check = faxOrderCheck($db, $id, $row);
        return ['order' => $linked, 'enabled' => false, 'revision' => $latest,
            'reason' => $check['reason'] === 'review_master_changed' ? 'order_master_changed'
                : ($linked['status'] === 'cancelled' ? 'order_cancelled' : 'order_exists')];
    }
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

// 待覆核、已取消的傳真訂單可用較新的核對版本重新送出；已預留請先取消，已出貨不可改。
const FAX_ORDER_RESUBMITTABLE = ['pending', 'cancelled'];

function faxCreatePendingOrder(PDO $db, string $id, int $revision, string $creator): array
{
    $db->beginTransaction();
    try {
        $document = faxDocument($db, $id, true);
        $existing = faxOrderLink($db, $id);
        if ($existing) {
            if ($revision <= (int)$existing['review_revision_no']) {
                $db->commit();
                return ['order' => $existing, 'created' => false];
            }
            $result = faxResubmitPendingOrder($db, $id, $existing, $revision, $creator);
            $db->commit();
            return $result;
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

/**
 * 以較新的核對版本覆寫既有傳真訂單（呼叫端已開交易並鎖住 fax_documents）。
 * 用途：主檔變動（review_master_changed）後重新核對、或取消後修改再送出。訂單回到待覆核，需重新整單預留。
 * 需要資料庫權限：UPDATE orders／fax_order_links、DELETE／INSERT order_lines。
 */
function faxResubmitPendingOrder(PDO $db, string $id, array $existing, int $revision, string $creator): array
{
    $orderId = $existing['order_id'];
    $lock = $db->prepare('SELECT status FROM orders WHERE order_id = ? FOR UPDATE');
    $lock->execute([$orderId]);
    $status = $lock->fetchColumn();
    if (!in_array($status, FAX_ORDER_RESUBMITTABLE, true)) {
        throw new FaxException('order_not_resubmittable', 409, 'status:' . $status);
    }
    $review = faxLatestOrderReview($db, $id);
    if (!$review || (int)$review['revision_no'] !== $revision) {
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
    $db->prepare("UPDATE orders SET customer_id = ?, delivery_date = ?, status = 'pending' WHERE order_id = ?")
        ->execute([$draft['customer_id'], $draft['delivery_date'], $orderId]);
    $db->prepare('DELETE FROM order_lines WHERE order_id = ?')->execute([$orderId]);
    $insertLine = $db->prepare('INSERT INTO order_lines (order_id, line_no, sku_id, quantity, quantity_kg) VALUES (?, ?, ?, ?, ?)');
    foreach ($draft['lines'] as $index => $line) {
        $insertLine->execute([$orderId, $index + 1, $line['sku_id'], $line['quantity'], $line['required_weight_kg']]);
    }
    $relink = $db->prepare('UPDATE fax_order_links SET review_revision_no = ?, creator_label = ? WHERE fax_id = ? AND order_id = ?');
    $relink->execute([$revision, $creator, $id, $orderId]);
    if ($relink->rowCount() !== 1) {
        throw new FaxException('order_link_conflict', 409, 'link_missing');
    }
    $linked = faxOrderLink($db, $id);
    return ['order' => $linked, 'created' => false, 'resubmitted' => true,
        'previous_revision' => (int)$existing['review_revision_no'], 'previous_status' => $status];
}
