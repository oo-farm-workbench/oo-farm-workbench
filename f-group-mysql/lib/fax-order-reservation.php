<?php
declare(strict_types=1);

require_once __DIR__ . '/fax-pending-orders.php';
require_once __DIR__ . '/accounting.php';

function reserveFaxOrder(PDO $db, string $orderId, mixed $pricing = null): array
{
    if (!preg_match('/^ORD-(SRC-FAX-([a-f0-9]{24}))$/D', $orderId, $identity)) {
        throw new FaxException('invalid_fax_order', 422);
    }
    [, $sourceId, $faxId] = $identity;
    $db->beginTransaction();
    try {
        lockWorkbenchInventory($db);

        $find = $db->prepare("SELECT source_id, channel, status, customer_id, received_date, delivery_date
            FROM orders WHERE order_id = ? FOR UPDATE");
        $find->execute([$orderId]);
        $order = $find->fetch();
        if (!$order || $order['channel'] !== 'FAX' || $order['source_id'] !== $sourceId) {
            throw new FaxException('fax_order_not_found', 404);
        }
        $link = faxOrderLink($db, $faxId);
        $document = faxDocument($db, $faxId);
        if (!$link || $link['order_id'] !== $orderId || $document['order_id'] !== $orderId
            || $document['source_id'] !== $sourceId) {
            throw new FaxException('fax_order_source_mismatch', 409);
        }
        if ($order['status'] === 'reserved') {
            $db->commit();
            return ['order_id' => $orderId, 'status' => 'reserved', 'already_reserved' => true, 'shortages' => []];
        }
        if ($order['status'] !== 'pending') {
            throw new FaxException('fax_order_status_conflict', 409);
        }

        $findLines = $db->prepare("SELECT line_no, sku_id, quantity, quantity_kg FROM order_lines
            WHERE order_id = ? ORDER BY line_no FOR UPDATE");
        $findLines->execute([$orderId]);
        $lines = $findLines->fetchAll();
        $demand = faxReservationDemand($db, $order, $link, $lines);

        $stockQuery = $db->prepare('SELECT sku_id, on_hand_kg, reserved_kg, available_kg
            FROM inventory_availability WHERE sku_id IN (' . implode(',', array_fill(0, count($demand), '?')) . ')');
        $stockQuery->execute(array_keys($demand));
        $stock = array_column($stockQuery->fetchAll(), null, 'sku_id');
        $shortages = [];
        foreach ($demand as $sku => $grams) {
            if (!isset($stock[$sku])) {
                throw new FaxException('fax_stock_unavailable', 409);
            }
            $available = (int)round((float)$stock[$sku]['available_kg'] * 1000);
            if ($grams > $available) {
                $shortages[] = $stock[$sku] + ['required_kg' => $grams / 1000,
                    'shortage_kg' => ($grams - max(0, $available)) / 1000];
            }
        }
        if ($shortages !== []) {
            $db->rollBack();
            return ['order_id' => $orderId, 'status' => 'pending', 'already_reserved' => false, 'shortages' => $shortages];
        }

        // The shared availability view counts all lines when this order becomes reserved.
        $update = $db->prepare("UPDATE orders SET status = 'reserved' WHERE order_id = ? AND status = 'pending'");
        $update->execute([$orderId]);
        if ($update->rowCount() !== 1) {
            throw new FaxException('fax_order_status_conflict', 409);
        }
        if (accountingEnabled($db)) accountingLockPrices($db, $orderId, $pricing, true);
        $db->commit();
        return ['order_id' => $orderId, 'status' => 'reserved', 'already_reserved' => false, 'shortages' => []];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function faxReservationDemand(PDO $db, array $order, array $link, array $lines): array
{
    $revision = $db->prepare('SELECT review_status, draft_json FROM fax_review_revisions
        WHERE fax_id = ? AND revision_no = ?');
    $revision->execute([$link['fax_id'], $link['review_revision_no']]);
    $row = $revision->fetch();
    if (!$row || $row['review_status'] !== 'ready' || $lines === []) {
        throw new FaxException('fax_order_source_mismatch', 409);
    }

    $snapshot = json_decode($row['draft_json'], false, 64, JSON_THROW_ON_ERROR);
    $attempt = $link['source_type'] === 'MANUAL' ? null : (int)$link['source_attempt_no'];
    $catalog = faxMasterCatalog($db, true);
    $checked = faxReviewCheckSource($db, $link['fax_id'], $attempt, $snapshot->draft, $catalog);
    $draft = $checked['draft'];
    if (!is_string($snapshot->catalog_signature ?? null)
        || !hash_equals($snapshot->catalog_signature, faxReviewCatalogSignature($draft, $catalog))) {
        throw new FaxException('fax_order_master_changed', 409);
    }
    if (!$checked['ready']) {
        throw new FaxException('fax_order_review_blocked', 409);
    }
    if ($order['customer_id'] !== $draft['customer_id'] || $order['delivery_date'] !== $draft['delivery_date']
        || $order['received_date'] !== $checked['date_bounds']['min_delivery_date'] || count($lines) !== count($draft['lines'])) {
        throw new FaxException('fax_order_source_mismatch', 409);
    }

    $milli = static fn (mixed $value, int $max = FAX_ORDER_LINE_MAX_MILLI): ?int =>
        is_numeric($value) ? faxMatchMilli((float)$value, $max) : null;
    $demand = [];
    foreach ($lines as $index => $line) {
        $source = $draft['lines'][$index];
        $sku = $line['sku_id'];
        $weight = $milli($line['quantity_kg']);
        if ((int)$line['line_no'] !== $index + 1 || $sku !== $source['sku_id']
            || $milli($line['quantity']) !== $milli($source['quantity'])
            || $weight === null || $weight !== $milli($source['required_weight_kg'])) {
            throw new FaxException('fax_order_line_mismatch', 409);
        }
        $demand[$sku] = ($demand[$sku] ?? 0) + $weight;
    }
    return $demand;
}

/**
 * 取消整張傳真訂單：待覆核或已預留 → 已取消（釋放預留）。已出貨不能取消；重複取消回傳 already_cancelled。
 * 取消後可在傳真核對保存新版本，再以新版本重新送出（faxCreatePendingOrder）。
 */
function cancelFaxOrder(PDO $db, string $orderId): array
{
    if (!preg_match('/^ORD-(SRC-FAX-([a-f0-9]{24}))$/D', $orderId, $identity)) {
        throw new FaxException('invalid_fax_order', 422);
    }
    [, $sourceId, $faxId] = $identity;
    $db->beginTransaction();
    try {
        lockWorkbenchInventory($db);
        $find = $db->prepare('SELECT source_id, channel, status FROM orders WHERE order_id = ? FOR UPDATE');
        $find->execute([$orderId]);
        $order = $find->fetch();
        if (!$order || $order['channel'] !== 'FAX' || $order['source_id'] !== $sourceId) {
            throw new FaxException('fax_order_not_found', 404);
        }
        $link = faxOrderLink($db, $faxId);
        if (!$link || $link['order_id'] !== $orderId) {
            throw new FaxException('fax_order_source_mismatch', 409);
        }
        if ($order['status'] === 'cancelled') {
            $db->commit();
            return ['order_id' => $orderId, 'status' => 'cancelled', 'already_cancelled' => true];
        }
        if (!in_array($order['status'], ['pending', 'reserved'], true)) {
            throw new FaxException('fax_order_status_conflict', 409, 'status:' . $order['status']);
        }
        $update = $db->prepare("UPDATE orders SET status = 'cancelled' WHERE order_id = ? AND status IN ('pending', 'reserved')");
        $update->execute([$orderId]);
        if ($update->rowCount() !== 1) {
            throw new FaxException('fax_order_status_conflict', 409);
        }
        $db->commit();
        return ['order_id' => $orderId, 'status' => 'cancelled', 'already_cancelled' => false, 'previous_status' => $order['status']];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
