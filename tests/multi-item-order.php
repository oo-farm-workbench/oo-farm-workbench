<?php
declare(strict_types=1);
// 在 web 容器內執行（接在 fax-demo-stock.php 之後、fax-order-flow.php 之前）：LINE／電話多品項訂單。
// 自動帶入多品項、整單預留（庫存不足、重複商品擋下）、整單出貨（逐項核對、全部成功才出貨）、
// 舊的單品項請求照舊可用、舊資料庫（沒有 shipment_lines、只有舊出貨紀錄）自動升級。
// 結束時取消留下的預留、把出貨扣掉的庫存加回去，不影響後面的傳真測試。
require_once '/srv/workbench/public/workbench-bootstrap.php';

function expectMulti(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function multiRequest(string $path, ?array $payload = null): array {
    $curl = curl_init(str_replace('line-webhook.php', $path, getenv('WEBHOOK_URL')));
    $headers = ['Host: 127.0.0.1:8787', 'Origin: http://127.0.0.1:8787'];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $body = (string)curl_exec($curl);
    $type = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), str_starts_with($type, 'application/json') ? json_decode($body, true) : $body, $type];
}

function multiStock(PDO $db, string $sku): array {
    $query = $db->prepare('SELECT ROUND(on_hand_kg * 1000) AS on_hand, ROUND(reserved_kg * 1000) AS reserved FROM inventory_availability WHERE sku_id = ?');
    $query->execute([$sku]);
    return array_map('intval', $query->fetch());
}

function multiLines(PDO $db, string $orderId): array {
    $query = $db->prepare('SELECT sku_id, quantity FROM order_lines WHERE order_id = ? ORDER BY line_no');
    $query->execute([$orderId]);
    return array_map(fn($row) => [$row['sku_id'], (float)$row['quantity']], $query->fetchAll());
}

function multiStatus(PDO $db, string $orderId): string {
    $query = $db->prepare('SELECT status FROM orders WHERE order_id = ?');
    $query->execute([$orderId]);
    return (string)$query->fetchColumn();
}

function multiTableExists(PDO $db, string $table): bool {
    $query = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $query->execute([$table]);
    return (bool)$query->fetchColumn();
}

$db = connectFarmDatabase();
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$photo = base64_encode((string)file_get_contents('/srv/workbench/public/attachments/label-5kg.png'));
$barcodes = $db->query("SELECT sku_id, barcode FROM products")->fetchAll(PDO::FETCH_KEY_PAIR);

// 舊資料庫：還沒有 shipment_lines（正式站升級前的狀態）
if (multiTableExists($db, 'shipment_lines')) {
    expectMulti((int)$db->query('SELECT COUNT(*) FROM shipment_lines')->fetchColumn() === 0, '測試前提：shipment_lines 沒有資料');
    $db->exec('DROP TABLE shipment_lines');
}
expectMulti(!multiTableExists($db, 'shipment_lines'), '模擬舊資料庫：沒有 shipment_lines');

$sources = [];
foreach (['legacy' => '測試舊單：高麗菜 1 箱', 'multi' => '我要2箱6kg的菠菜和1袋1kg玉米筍', 'short' => '測試庫存不足',
    'dup' => '測試重複商品'] as $key => $text) {
    $sources[$key] = 'SRC-LINE-' . substr(hash('sha256', 'multi-item-' . $key), 0, 26);
    $db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, 'TESTSENDER02', ?, NOW())")
        ->execute(['multi-item-' . $key, $sources[$key], $text]);
}
$order = static fn(string $key): string => 'ORD-' . $sources[$key];

// 擷取：LINE 文字自動帶入多品項
[$code, $state] = multiRequest('api.php');
$source = array_values(array_filter($state['line_sources'], fn($row) => $row['source_id'] === $sources['multi']))[0] ?? null;
expectMulti($code === 200 && $source && array_map(fn($line) => [$line['sku_id'], (float)$line['quantity'], $line['source_unit']], $source['lines'])
    === [['SKU-017', 2.0, '箱'], ['SKU-I', 1.0, '袋']], 'LINE 多品項訊息自動帶入 菠菜 2 箱、玉米筍 1 袋');
expectMulti($source['sku'] === null && str_contains($source['review_note'], '多個品項'), '多品項時舊的單一欄位留空並提示逐項核對');
expectMulti(!multiTableExists($db, 'shipment_lines'), '讀取工作台不會建立資料表');

// 舊的單品項請求照舊可用
[$code, $state] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['legacy'], 'customer_id' => 'C01',
    'sku' => 'SKU-A', 'quantity' => '1', 'weight' => '', 'date' => $tomorrow]);
$legacyOrder = array_values(array_filter($state['orders'] ?? [], fn($row) => $row['id'] === $sources['legacy']))[0] ?? null;
expectMulti($code === 200 && $legacyOrder && count($legacyOrder['lines']) === 1 && $legacyOrder['lines'][0]['sku'] === 'SKU-A'
    && $legacyOrder['sku'] === 'SKU-A', '舊格式（單一 sku／quantity）預留照舊可用，state 帶 lines');

// 舊版程式寫的出貨紀錄（只有 shipments 一列）
$db->beginTransaction();
$db->prepare("INSERT INTO shipments (order_id, sku_id, lot_reference, quantity, quantity_kg, operator_name, photo_mime, photo)
    VALUES (?, 'SKU-A', 'LOT-OLD-01', 1, 5, '舊版', 'image/png', ?)")->execute([$order('legacy'), base64_decode($photo)]);
$db->exec("UPDATE products SET on_hand_kg = on_hand_kg - 5 WHERE sku_id = 'SKU-A'");
$db->prepare("UPDATE orders SET status = 'shipped' WHERE order_id = ?")->execute([$order('legacy')]);
$db->commit();
[$code, $state] = multiRequest('api.php');
$old = array_values(array_filter($state['shipments'], fn($row) => $row['order_id'] === $order('legacy')));
expectMulti(count($old) === 1 && $old[0]['sku_id'] === 'SKU-A' && $old[0]['lot_reference'] === 'LOT-OLD-01' && (int)$old[0]['line_no'] === 1,
    '升級前：舊出貨紀錄照常顯示');

// 多品項預留
$sku017 = multiStock($db, 'SKU-017');
$skuI = multiStock($db, 'SKU-I');
$multiLines = [['sku' => 'SKU-017', 'quantity' => '2', 'weight' => ''], ['sku' => 'SKU-I', 'quantity' => '1', 'weight' => '']];
[$code, $state] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['multi'], 'customer_id' => 'C01',
    'date' => $tomorrow, 'lines' => $multiLines]);
expectMulti($code === 200 && multiLines($db, $order('multi')) === [['SKU-017', 2.0], ['SKU-I', 1.0]], '多品項整單預留寫入兩列明細');
expectMulti(multiStock($db, 'SKU-017')['reserved'] === $sku017['reserved'] + 12000 && multiStock($db, 'SKU-I')['reserved'] === $skuI['reserved'] + 1000,
    '每個品項各自佔用庫存（菠菜 12 kg、玉米筍 1 kg）');
$multiOrder = array_values(array_filter($state['orders'], fn($row) => $row['id'] === $sources['multi']))[0];
expectMulti(array_column($multiOrder['lines'], 'sku') === ['SKU-017', 'SKU-I'] && array_column($multiOrder['lines'], 'line_no') === [1, 2],
    'state 的訂單帶全部明細');

// 改單：少一列會刪掉多出來的舊列，再改回兩列
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['multi'], 'customer_id' => 'C01',
    'date' => $tomorrow, 'lines' => [['sku' => 'SKU-I', 'quantity' => '2']]]);
expectMulti($code === 200 && multiLines($db, $order('multi')) === [['SKU-I', 2.0]]
    && multiStock($db, 'SKU-017')['reserved'] === $sku017['reserved'], '改成一個品項：多出的列刪掉、釋放菠菜預留');
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['multi'], 'customer_id' => 'C01',
    'date' => $tomorrow, 'lines' => array_reverse($multiLines)]);
expectMulti($code === 200 && multiLines($db, $order('multi')) === [['SKU-I', 1.0], ['SKU-017', 2.0]], '換列順序也能整單覆寫（不撞 UNIQUE）');
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['multi'], 'customer_id' => 'C01',
    'date' => $tomorrow, 'lines' => $multiLines]);
expectMulti($code === 200 && multiLines($db, $order('multi')) === [['SKU-017', 2.0], ['SKU-I', 1.0]], '改回原本兩列');

// 庫存不足：扣掉其他訂單的預留後，剛好多 1 箱就擋，整單不寫入
$free = intdiv(multiStock($db, 'SKU-017')['on_hand'] - multiStock($db, 'SKU-017')['reserved'], 6000);
$held = sprintf('其他訂單已預留 %.3f kg', multiStock($db, 'SKU-017')['reserved'] / 1000);
[$code, $body] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['short'], 'customer_id' => 'C02', 'date' => $tomorrow,
    'lines' => [['sku' => 'SKU-I', 'quantity' => '1'], ['sku' => 'SKU-017', 'quantity' => (string)($free + 1)]]]);
expectMulti($code === 422 && str_starts_with($body['error'], '第 2 項：庫存不足') && str_contains($body['error'], $held),
    '第 2 項庫存不足（扣掉其他訂單預留）整單擋下');
expectMulti(multiStatus($db, $order('short')) === '' && multiLines($db, $order('short')) === [], '庫存不足時整單都沒寫入');
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['short'], 'customer_id' => 'C02', 'date' => $tomorrow,
    'lines' => [['sku' => 'SKU-I', 'quantity' => '1'], ['sku' => 'SKU-017', 'quantity' => (string)$free]]]);
expectMulti($code === 200 && multiStatus($db, $order('short')) === 'reserved', '剛好用完可用量可以預留');
[$code] = multiRequest('api.php', ['action' => 'cancel', 'source' => $sources['short']]);
expectMulti($code === 200 && multiStatus($db, $order('short')) === 'cancelled', '取消多品項訂單釋放全部預留');

// 同一 SKU 重複列、整箱整袋、空明細
[$code, $body] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['dup'], 'customer_id' => 'C02', 'date' => $tomorrow,
    'lines' => [['sku' => 'SKU-I', 'quantity' => '1'], ['sku' => 'SKU-017', 'quantity' => '1'], ['sku' => 'SKU-I', 'quantity' => '2']]]);
expectMulti($code === 422 && str_contains($body['error'], '第 1 項和第 3 項是同一個商品'), '同一 SKU 重複列擋下');
[$code, $body] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['dup'], 'customer_id' => 'C02', 'date' => $tomorrow,
    'lines' => [['sku' => 'SKU-I', 'quantity' => '1'], ['sku' => 'SKU-017', 'quantity' => '1.5']]]);
expectMulti($code === 422 && str_starts_with($body['error'], '第 2 項：訂購數量必須是整數'), '每列都檢查整箱整袋');
[$code, $body] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['dup'], 'customer_id' => 'C02', 'date' => $tomorrow,
    'lines' => []]);
expectMulti($code === 422 && str_contains($body['error'], '沒有任何品項'), '沒有品項擋下');
expectMulti(multiStatus($db, $order('dup')) === '', '驗證失敗都沒寫入');

// 整單出貨
$shipLines = [
    ['line_no' => 1, 'barcode' => $barcodes['SKU-017'], 'lot' => 'LOT-017-01', 'quantity' => '2', 'weight' => ''],
    ['line_no' => 2, 'barcode' => $barcodes['SKU-I'], 'lot' => 'LOT-I01', 'quantity' => '1', 'weight' => ''],
];
$ship = static fn(array $lines, array $extra = []) => multiRequest('api.php', ['action' => 'ship', 'source' => $sources['multi'],
    'photo' => $photo, 'operator' => '測試', 'lines' => $lines] + $extra);
$before = [multiStock($db, 'SKU-017'), multiStock($db, 'SKU-I')];
[$code, $body] = multiRequest('api.php', ['action' => 'ship', 'source' => $sources['multi'], 'photo' => $photo, 'operator' => '測試',
    'barcode' => $barcodes['SKU-017'], 'lot' => 'LOT-017-01', 'quantity' => '2', 'weight' => '']);
expectMulti($code === 422 && str_contains($body['error'], '2 個品項'), '多品項訂單用舊的單品項格式出貨會被擋');
[$code, $body] = $ship([$shipLines[0]]);
expectMulti($code === 422 && str_contains($body['error'], '第 2 項') && str_contains($body['error'], '還沒核對'), '少核對一個品項不能出貨');
[$code, $body] = $ship([$shipLines[0], ['barcode' => $barcodes['SKU-A']] + $shipLines[1]]);
expectMulti($code === 422 && str_starts_with($body['error'], '第 2 項 玉米筍') && str_contains($body['error'], '條碼與訂單規格不符'), '第 2 項條碼不符擋下');
[$code, $body] = $ship([$shipLines[0], ['quantity' => '2'] + $shipLines[1]]);
expectMulti($code === 422 && str_contains($body['error'], '實出數量與預留訂單不符'), '第 2 項實出數量不符擋下');
[$code, $body] = $ship([$shipLines[0], ['lot' => '批次'] + $shipLines[1]]);
expectMulti($code === 422 && str_contains($body['error'], '請填寫批次'), '每個品項都要有效批次');
expectMulti(multiStatus($db, $order('multi')) === 'reserved' && [multiStock($db, 'SKU-017'), multiStock($db, 'SKU-I')] === $before
    && (int)$db->query("SELECT COUNT(*) FROM shipments WHERE order_id = " . $db->quote($order('multi')))->fetchColumn() === 0,
    '出貨失敗時什麼都沒寫入（訂單仍是已預留、庫存不變）');
[$code, $state] = $ship($shipLines);
expectMulti($code === 200 && multiStatus($db, $order('multi')) === 'shipped', '多品項整單出貨成功，訂單改成已出貨');
expectMulti(multiTableExists($db, 'shipment_lines'), '第一次出貨自動建立 shipment_lines');
expectMulti(multiStock($db, 'SKU-017') === ['on_hand' => $before[0]['on_hand'] - 12000, 'reserved' => $before[0]['reserved'] - 12000]
    && multiStock($db, 'SKU-I') === ['on_hand' => $before[1]['on_hand'] - 1000, 'reserved' => $before[1]['reserved'] - 1000],
    '每個品項都扣現有量並釋放預留');
$rows = array_values(array_filter($state['shipments'], fn($row) => $row['order_id'] === $order('multi')));
expectMulti(array_map(fn($row) => [(int)$row['line_no'], $row['sku_id'], $row['lot_reference']], $rows)
    === [[1, 'SKU-017', 'LOT-017-01'], [2, 'SKU-I', 'LOT-I01']], '出貨紀錄每個品項一列、各自的批次');
$old = array_values(array_filter($state['shipments'], fn($row) => $row['order_id'] === $order('legacy')));
expectMulti(count($old) === 1 && $old[0]['sku_id'] === 'SKU-A' && $old[0]['lot_reference'] === 'LOT-OLD-01', '升級後：舊出貨紀錄仍正確顯示');
foreach (['multi', 'legacy'] as $key) {
    [$code, , $type] = multiRequest('api.php?shipment_photo=' . rawurlencode($order($key)));
    expectMulti($code === 200 && $type === 'image/png', ($key === 'multi' ? '多品項' : '舊') . '出貨照片可開啟');
}
[$code, $body] = $ship($shipLines);
expectMulti($code === 422, '已出貨的訂單不能再出貨');
[$code, $body] = multiRequest('api.php', ['action' => 'reserve', 'source' => $sources['multi'], 'customer_id' => 'C01',
    'date' => $tomorrow, 'lines' => $multiLines]);
expectMulti($code === 422 && str_contains($body['error'], '已完成出貨'), '已出貨的多品項訂單不能再改');

// 單品項 LINE 訂單用新的 lines 格式出貨（建表後）
$single = 'SRC-LINE-' . substr(hash('sha256', 'multi-item-single'), 0, 26);
$db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES ('multi-item-single', ?, 'TESTSENDER02', '高麗菜一箱', NOW())")
    ->execute([$single]);
multiRequest('api.php', ['action' => 'reserve', 'source' => $single, 'customer_id' => 'C01', 'date' => $tomorrow,
    'lines' => [['sku' => 'SKU-A', 'quantity' => '1']]]);
[$code] = multiRequest('api.php', ['action' => 'ship', 'source' => $single, 'photo' => $photo, 'operator' => '測試',
    'barcode' => $barcodes['SKU-A'], 'lot' => 'LOT-A01', 'quantity' => '1', 'weight' => '']);
expectMulti($code === 200 && multiStatus($db, 'ORD-' . $single) === 'shipped', '單品項訂單用舊出貨格式照舊可出貨');
$line = $db->prepare('SELECT sku_id, lot_reference FROM shipment_lines WHERE order_id = ?');
$line->execute(['ORD-' . $single]);
expectMulti($line->fetchAll(PDO::FETCH_NUM) === [['SKU-A', 'LOT-A01']], '單品項出貨也記一列明細');

// 電話改單示範（SRC-DEMO-02 改 SRC-DEMO-01）
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => 'SRC-DEMO-01', 'sku' => 'SKU-A', 'quantity' => '2', 'date' => '2026-12-01']);
expectMulti($code === 200 && multiLines($db, 'ORD-SRC-DEMO-01') === [['SKU-A', 2.0]], '示範 LINE 單照舊預留');
[$code] = multiRequest('api.php', ['action' => 'reserve', 'source' => 'SRC-DEMO-02', 'date' => '2026-12-01',
    'lines' => [['sku' => 'SKU-A', 'quantity' => '3', 'weight' => '']]]);
$channel = $db->query("SELECT channel FROM orders WHERE order_id = 'ORD-SRC-DEMO-01'")->fetchColumn();
expectMulti($code === 200 && $channel === 'PHONE' && multiLines($db, 'ORD-SRC-DEMO-01') === [['SKU-A', 3.0]], '電話改單示範改到原 LINE 訂單');
[$code] = multiRequest('api.php', ['action' => 'cancel', 'source' => 'SRC-DEMO-01']);
expectMulti($code === 200, '示範單取消釋放預留');

// 收尾：出貨扣掉的庫存加回去，讓後面的傳真測試庫存與原本相同
$db->exec("UPDATE products SET on_hand_kg = on_hand_kg + 10 WHERE sku_id = 'SKU-A'");
$db->exec("UPDATE products SET on_hand_kg = on_hand_kg + 12 WHERE sku_id = 'SKU-017'");
$db->exec("UPDATE products SET on_hand_kg = on_hand_kg + 1 WHERE sku_id = 'SKU-I'");
