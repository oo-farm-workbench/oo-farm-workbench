<?php
declare(strict_types=1);
// 在 web 容器內執行（接在 fax-demo-stock.php 之後，庫存已補足）：傳真訂單整單預留、取消、單品項與多品項出貨、改單重新送出。
// 用人工核對版本建單（不呼叫 AI），傳真檔用 tests/fixtures/fax 的模擬傳真。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/fax-recognition.php';
require_once '/srv/workbench/lib/fax-order-reservation.php';

function expectFlow(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function flowRejected(callable $operation, string $reason): bool {
    try {
        $operation();
    } catch (FaxException $error) {
        return $error->reason === $reason;
    }
    return false;
}

function flowPost(string $path, array $payload): array {
    $curl = curl_init(str_replace('line-webhook.php', $path, getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787', 'Origin: http://127.0.0.1:8787',
            'Content-Type: application/json']]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
}

function flowDraft(array $order, string $reason = '人工抄錄測試傳真'): stdClass {
    return (object)[
        'customer_id' => $order['suggested_customer_id'], 'order_date' => $order['order_date'],
        'delivery_date' => $order['delivery_date'], 'notes' => '', 'operator' => '測試', 'reason' => $reason,
        'lines' => array_map(static fn(array $line): stdClass => (object)[
            'sku_id' => $line['sku_id'], 'package_spec' => $line['package_spec'], 'unit' => $line['unit'],
            'quantity' => $line['quantity'], 'actual_weight_kg' => '', 'quantity_confirmed' => true,
        ], $order['lines']),
        'resolutions' => new stdClass(),
    ];
}

function flowSave(PDO $db, string $faxId, int $expected, stdClass $draft): array {
    return faxReviewSave($db, $faxId, null, (object)['request_id' => bin2hex(random_bytes(16)),
        'expected_revision' => $expected, 'draft' => $draft]);
}

function flowCreate(PDO $db, array $order, string $fixture): array {
    $document = faxStoreDocument($db, (string)file_get_contents('/tests/fixtures/fax/' . $fixture), $fixture,
        $order['order_date'] . ' 01:00:00');
    $saved = flowSave($db, $document['id'], 0, flowDraft($order));
    if (!$saved['ready']) {
        throw new RuntimeException('review not ready for ' . $fixture);
    }
    $created = faxCreatePendingOrder($db, $document['id'], $saved['revision'], '測試');
    return ['fax_id' => $document['id'], 'order_id' => $created['order']['order_id']];
}

function flowStatus(PDO $db, string $orderId): string {
    $query = $db->prepare('SELECT status FROM orders WHERE order_id = ?');
    $query->execute([$orderId]);
    return (string)$query->fetchColumn();
}

function flowStock(PDO $db, string $sku): array {
    $query = $db->prepare('SELECT ROUND(on_hand_kg * 1000) AS on_hand, ROUND(reserved_kg * 1000) AS reserved FROM inventory_availability WHERE sku_id = ?');
    $query->execute([$sku]);
    return array_map('intval', $query->fetch());
}

$db = connectFarmDatabase();
$orders = json_decode((string)file_get_contents('/datasets/fax-demo/orders.json'), true, 16, JSON_THROW_ON_ERROR)['orders'];
$created = [];
foreach ($orders as $order) {
    $created[$order['fixture']] = flowCreate($db, $order, $order['fixture']);
}
expectFlow(count($created) === 5, '五張測試傳真都建成待覆核訂單');
foreach ($created as $fixture => $order) {
    $result = reserveFaxOrder($db, $order['order_id']);
    expectFlow($result['status'] === 'reserved' && $result['shortages'] === [], $fixture . ' 整單預留成功');
}

// 取消：已預留 → 已取消，釋放預留
$daoxiang = $created['稻香便當_2026-12-14.pdf'];
$before = flowStock($db, 'SKU-A');
[$code, $body] = flowPost('fax-api.php?action=cancel-fax', ['order_id' => $daoxiang['order_id']]);
expectFlow($code === 200 && $body['status'] === 'cancelled' && $body['already_cancelled'] === false
    && $body['previous_status'] === 'reserved', '已預留的傳真訂單可取消');
expectFlow(flowStatus($db, $daoxiang['order_id']) === 'cancelled', '訂單狀態寫成已取消');
expectFlow(flowStock($db, 'SKU-A')['reserved'] === $before['reserved'] - 15000 && flowStock($db, 'SKU-A')['on_hand'] === $before['on_hand'],
    '取消釋放 15 kg 高麗菜預留、現有量不變');
[$code, $body] = flowPost('fax-api.php?action=cancel-fax', ['order_id' => $daoxiang['order_id']]);
expectFlow($code === 200 && $body['already_cancelled'] === true, '重複取消回報先前已取消');
expectFlow(flowRejected(static fn() => reserveFaxOrder($db, $daoxiang['order_id']), 'fax_order_status_conflict'), '已取消的訂單不能直接預留');
[$code, $body] = flowPost('fax-api.php?action=cancel-fax', ['order_id' => 'ORD-SRC-DEMO-01']);
expectFlow($code === 422 && $body['error'] === 'invalid_fax_order', '取消只接受傳真訂單編號');

// 單品項傳真訂單走既有出貨流程
$single = ['suggested_customer_id' => 'C01', 'order_date' => '2026-12-15', 'delivery_date' => '2026-12-16',
    'lines' => [['sku_id' => 'SKU-A', 'package_spec' => '5 kg／箱', 'unit' => '箱', 'quantity' => '1']]];
$singleOrder = flowCreate($db, $single, 'missing-unit.png');
expectFlow(reserveFaxOrder($db, $singleOrder['order_id'])['status'] === 'reserved', '單品項傳真訂單預留');
$barcode = $db->query("SELECT barcode FROM products WHERE sku_id = 'SKU-A'")->fetchColumn();
$photo = base64_encode((string)file_get_contents('/srv/workbench/public/attachments/label-5kg.png'));
$source = substr($singleOrder['order_id'], 4);
$before = flowStock($db, 'SKU-A');
[$code, $state] = flowPost('api.php', ['action' => 'ship', 'source' => $source, 'barcode' => $barcode, 'photo' => $photo,
    'lot' => 'LOT-A01', 'quantity' => '1', 'weight' => '', 'operator' => '測試']);
expectFlow($code === 200 && flowStatus($db, $singleOrder['order_id']) === 'shipped', '單品項傳真訂單可出貨');
expectFlow(flowStock($db, 'SKU-A') === ['on_hand' => $before['on_hand'] - 5000, 'reserved' => $before['reserved'] - 5000],
    '出貨扣 5 kg 現有量並釋放預留');
expectFlow(in_array($singleOrder['order_id'], array_column($state['shipments'], 'order_id'), true), '出貨紀錄出現在工作台');
[$code, $body] = flowPost('fax-api.php?action=cancel-fax', ['order_id' => $singleOrder['order_id']]);
expectFlow($code === 409 && $body['error'] === 'fax_order_status_conflict', '已出貨的傳真訂單不能取消');
$qinghe = substr($created['青禾廚房_2026-12-11.pdf']['order_id'], 4);
[$code, $body] = flowPost('api.php', ['action' => 'ship', 'source' => $qinghe, 'barcode' => $barcode, 'photo' => $photo,
    'lot' => 'LOT-A01', 'quantity' => '2', 'weight' => '', 'operator' => '測試']);
expectFlow($code === 422 && str_contains($body['error'], '個品項'), '多品項傳真訂單要逐項核對，不能用單品項格式出貨');
// 多品項傳真訂單整單出貨：每個品項各自的條碼、批次、數量（實秤品項帶重量）
$items = $db->prepare('SELECT l.line_no, l.sku_id, l.quantity, l.quantity_kg, p.barcode FROM order_lines l
    JOIN products p USING (sku_id) WHERE l.order_id = ? ORDER BY l.line_no');
$items->execute(['ORD-' . $qinghe]);
$items = $items->fetchAll();
expectFlow(count($items) > 1, '測試資料：青禾傳真單是多品項');
$shipLines = array_map(static fn(array $item): array => ['line_no' => (int)$item['line_no'], 'barcode' => $item['barcode'],
    'lot' => 'LOT-FAX-' . $item['line_no'], 'quantity' => $item['quantity'], 'weight' => $item['quantity_kg']], $items);
$before = array_combine(array_column($items, 'sku_id'), array_map(static fn(array $item): array => flowStock($db, $item['sku_id']), $items));
$wrong = $shipLines;
$wrong[count($wrong) - 1]['barcode'] = 'NOT-A-BARCODE';
[$code, $body] = flowPost('api.php', ['action' => 'ship', 'source' => $qinghe, 'photo' => $photo, 'operator' => '測試', 'lines' => $wrong]);
expectFlow($code === 422 && str_contains($body['error'], '條碼與訂單規格不符') && flowStatus($db, 'ORD-' . $qinghe) === 'reserved',
    '多品項傳真單有一項條碼不符就整單不出貨');
[$code, $state] = flowPost('api.php', ['action' => 'ship', 'source' => $qinghe, 'photo' => $photo, 'operator' => '測試', 'lines' => $shipLines]);
expectFlow($code === 200 && flowStatus($db, 'ORD-' . $qinghe) === 'shipped', '多品項傳真訂單整單出貨');
$moved = true;
foreach ($items as $item) {
    $grams = (int)round((float)$item['quantity_kg'] * 1000);
    $moved = $moved && flowStock($db, $item['sku_id']) === ['on_hand' => $before[$item['sku_id']]['on_hand'] - $grams,
        'reserved' => $before[$item['sku_id']]['reserved'] - $grams];
}
expectFlow($moved, '多品項傳真出貨每個品項都扣現有量並釋放預留');
$rows = array_values(array_filter($state['shipments'], static fn(array $row): bool => $row['order_id'] === 'ORD-' . $qinghe));
expectFlow(array_column($rows, 'lot_reference') === array_column($shipLines, 'lot'), '多品項傳真出貨紀錄每項一列');
[$code, $body] = flowPost('api.php', ['action' => 'reserve', 'source' => $qinghe, 'sku' => 'SKU-A', 'quantity' => '1', 'date' => '2026-12-20']);
expectFlow($code === 422 && str_contains($body['error'], '傳真訂單詳情'), '傳真訂單不能從 LINE／電話表單預留');

// 改單重新送出：已取消的訂單保存新核對版本後重新送出（回到待覆核）
$daoxiangSource = $orders[4];
expectFlow($daoxiangSource['fixture'] === '稻香便當_2026-12-14.pdf', '測試資料順序');
$edited = flowDraft($daoxiangSource, '客戶來電改成高麗菜 2 箱');
$edited->lines[0]->quantity = '2';
$saved = flowSave($db, $daoxiang['fax_id'], 1, $edited);
$state = faxOrderState($db, $daoxiang['fax_id']);
expectFlow($state['resubmit'] === true && $state['enabled'] === true && $state['revision'] === 2, '已取消訂單有新核對版本時可重新送出');
$result = faxCreatePendingOrder($db, $daoxiang['fax_id'], $saved['revision'], '測試二');
expectFlow($result['resubmitted'] === true && $result['previous_status'] === 'cancelled'
    && flowStatus($db, $daoxiang['order_id']) === 'pending' && (int)$result['order']['review_revision_no'] === 2, '重新送出後訂單回到待覆核並連到新版本');
$lines = $db->prepare('SELECT sku_id, quantity_kg FROM order_lines WHERE order_id = ? ORDER BY line_no');
$lines->execute([$daoxiang['order_id']]);
expectFlow($lines->fetchAll(PDO::FETCH_KEY_PAIR) === ['SKU-A' => '10.000', 'SKU-D' => '5.000', 'SKU-C' => '4.000'], '訂單明細改成新版本內容');
expectFlow(faxCreatePendingOrder($db, $daoxiang['fax_id'], 1, '測試')['created'] === false
    && flowStatus($db, $daoxiang['order_id']) === 'pending', '用舊版本送出不會改單');

// 主檔變動卡住預留 → 回到核對保存新版本 → 重新送出 → 可預留
$db->exec("UPDATE customers SET display_name = '稻香食堂本店（虛構）' WHERE customer_id = 'C17'");
expectFlow(flowRejected(static fn() => reserveFaxOrder($db, $daoxiang['order_id']), 'fax_order_master_changed'), '主檔變動後預留被擋');
$state = faxOrderState($db, $daoxiang['fax_id']);
expectFlow($state['reason'] === 'order_master_changed' && $state['enabled'] === false, '訂單狀態提示主檔已變更');
$saved = flowSave($db, $daoxiang['fax_id'], 2, $edited);
$state = faxOrderState($db, $daoxiang['fax_id']);
expectFlow($saved['ready'] && $state['resubmit'] === true && $state['enabled'] === true, '依新主檔重新核對後可重新送出');
faxCreatePendingOrder($db, $daoxiang['fax_id'], $saved['revision'], '測試二');
$result = reserveFaxOrder($db, $daoxiang['order_id']);
expectFlow($result['status'] === 'reserved' && $result['shortages'] === [], '重新送出後可整單預留');
$db->exec("UPDATE customers SET display_name = '稻香食堂（虛構）' WHERE customer_id = 'C17'");

// 已預留的訂單不能直接改單（要先取消）
$heri = $created['禾日小館_2026-12-10.pdf'];
$saved = flowSave($db, $heri['fax_id'], 1, flowDraft($orders[0], '測試改單'));
$state = faxOrderState($db, $heri['fax_id']);
expectFlow($state['enabled'] === false && empty($state['resubmit']), '已預留訂單不提供重新送出');
expectFlow(flowRejected(static fn() => faxCreatePendingOrder($db, $heri['fax_id'], $saved['revision'], '測試'), 'order_not_resubmittable')
    && flowStatus($db, $heri['order_id']) === 'reserved', '已預留訂單直接重新送出會被擋，預留不變');
