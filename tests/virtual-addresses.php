<?php
declare(strict_types=1);
// 虛構送貨地址 seed（migrations/016）＋綁定的 LINE 帳號自動帶入客戶預設地址（在 web 容器內執行，假 LINE）。
// 要排在 phase2-drafts.php 之後（C03、C04 已經有地址，驗證不覆蓋）。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/order-drafts.php';
require_once '/srv/workbench/lib/line-customer.php';
require_once '/srv/workbench/lib/schema-migrations.php';
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') require_once '/srv/workbench/lib/accounting.php';
const VA_REPLY_LOG = '/tmp/line-reply-calls.log';

function va(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function vaApi(?array $payload = null): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    $headers = ['Host: 127.0.0.1:8787'];
    if ($payload !== null) {
        $headers = array_merge($headers, ['Origin: http://127.0.0.1:8787', 'Content-Type: application/json']);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true), $body];
}
function vaSay(string $user, string $id, string $text, int $minutesAgo = 0): string {
    $payload = json_encode(['events' => [['type' => 'message', 'timestamp' => (int)((microtime(true) - $minutesAgo * 60) * 1000),
        'source' => ['type' => 'user', 'userId' => $user], 'replyToken' => 'va-' . $id,
        'message' => ['type' => 'text', 'id' => $id, 'text' => $text]]]], JSON_UNESCAPED_UNICODE);
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json',
            'X-Line-Signature: ' . base64_encode(hash_hmac('sha256', $payload, 'test-channel-secret', true))]]);
    curl_exec($curl);
    va(curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200, 'webhook ' . $id);
    return 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26);
}
function vaReplies(string $id): array {
    $found = [];
    foreach (is_file(VA_REPLY_LOG) ? file(VA_REPLY_LOG, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $row = json_decode($line, true);
        if (($row['token'] ?? null) === 'va-' . $id) $found[] = $row['text'];
    }
    return $found;
}
function vaCard(array $state, string $source): ?array {
    foreach ($state['line_sources'] as $row) if ($row['source_id'] === $source) return $row;
    return null;
}
function vaBook(PDO $db): array {
    return $db->query('SELECT address_id, customer_id, label, address, is_default FROM customer_addresses ORDER BY address_id')->fetchAll();
}
function vaApply(PDO $db): void {
    $sql = str_replace("\r\n", "\n", (string)file_get_contents('/migrations/016-virtual-customer-addresses.sql'));
    foreach (schemaMigrationStatements($sql) as $statement) $db->exec($statement);
}

$db = connectFarmDatabase();
customerMasterReady($db, true);
// 1. seed：已有地址的客戶不動，其他客戶各一個預設地址
$before = vaBook($db);
$had = array_unique(array_column($before, 'customer_id'));
va(in_array('C03', $had, true) && in_array('C04', $had, true), '前置：C03、C04 已經有地址（phase2 測試建的）');
vaApply($db);
$after = vaBook($db);
$customers = $db->query('SELECT customer_id FROM customers ORDER BY customer_id')->fetchAll(PDO::FETCH_COLUMN);
$old = array_filter($after, fn($r) => in_array($r['customer_id'], $had, true));
va(array_values($old) == array_values($before), '已有地址的客戶完全不變（不覆蓋、不加）');
$seeded = array_values(array_filter($after, fn($r) => !in_array($r['customer_id'], $had, true)));
$byCustomer = array_count_values(array_column($seeded, 'customer_id'));
$missing = array_diff($customers, $had, array_keys($byCustomer));
va(!$missing && max($byCustomer) === 1 && count($seeded) === count($customers) - count($had),
    '其他客戶各補一個地址（' . count($seeded) . ' 位）' . ($missing ? ' 缺：' . implode(',', $missing) : ''));
va(!array_filter($seeded, fn($r) => (int)$r['is_default'] !== 1 || $r['label'] !== '虛構示範地址'), '補的地址都是預設、名稱標「虛構示範地址」');
$all = array_column($after, 'address');
va(count(array_unique($all)) === count($all), '每位客戶地址都不同');
// 郵遞區號對照（中華郵政 3 碼）：只列 seed 用到的行政區
$zip = ['新竹市東區' => '300', '新竹市北區' => '300', '新竹市香山區' => '300', '新竹縣竹北市' => '302', '新竹縣湖口鄉' => '303',
    '新竹縣新豐鄉' => '304', '新竹縣新埔鎮' => '305', '新竹縣芎林鄉' => '307', '新竹縣寶山鄉' => '308', '新竹縣竹東鎮' => '310',
    '臺北市中正區' => '100', '臺北市大同區' => '103', '臺北市中山區' => '104', '臺北市松山區' => '105', '臺北市大安區' => '106',
    '臺北市萬華區' => '108', '臺北市信義區' => '110', '臺北市士林區' => '111', '臺北市北投區' => '112', '臺北市內湖區' => '114',
    '臺北市南港區' => '115', '臺北市文山區' => '116', '新北市板橋區' => '220', '新北市汐止區' => '221', '新北市新店區' => '231',
    '新北市永和區' => '234', '新北市中和區' => '235', '新北市土城區' => '236', '新北市三重區' => '241', '新北市新莊區' => '242',
    '新北市林口區' => '244', '新北市淡水區' => '251', '桃園市中壢區' => '320', '桃園市平鎮區' => '324', '桃園市龍潭區' => '325',
    '桃園市楊梅區' => '326', '桃園市桃園區' => '330', '桃園市龜山區' => '333', '桃園市八德區' => '334', '桃園市蘆竹區' => '338',
    '苗栗縣竹南鎮' => '350', '苗栗縣頭份市' => '351', '苗栗縣苗栗市' => '360', '臺中市北區' => '404', '臺中市西屯區' => '407',
    '臺中市南屯區' => '408', '臺中市豐原區' => '420'];
$bad = array_filter($seeded, function ($r) use ($zip) {
    if (!preg_match('/^(\d{3})(\p{Han}{2}[市縣]\p{Han}{1,2}[區市鎮鄉])\p{Han}+?[路街](?:[一二三]段)?(?:\d+巷)?\d+號(?:\d樓)?$/u', $r['address'], $m)) return true;
    return ($zip[$m[2]] ?? null) !== $m[1];
});
va(!$bad, '地址格式：郵遞區號＋縣市區＋路街＋門牌，郵遞區號和行政區相符' . ($bad ? '：' . implode('、', array_column($bad, 'address')) : ''));
$c10 = array_values(array_filter($seeded, fn($r) => $r['customer_id'] === 'C10'))[0] ?? null;
va($c10 && str_starts_with($c10['address'], '221新北市汐止區'), 'C10 一葉茶屋的虛構地址：' . ($c10['address'] ?? '無'));
vaApply($db);
va(vaBook($db) == $after, '重跑 seed：0 變更');

// 2. 綁定的 LINE 帳號（訊息沒寫店名）→ LINE 回覆帶入綁定客戶與預設地址
$user = 'U' . str_repeat('7', 31) . 'c';
$sender = lineSenderCode($user);
lineCustomerTablesReady($db, true);
$db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at) VALUES (?, 'C10', 'workbench', NULL, NOW())
    ON DUPLICATE KEY UPDATE customer_id = 'C10'")->execute([$sender]);
@unlink(VA_REPLY_LOG);
$a = vaSay($user, 'va-a', '我要一箱高麗菜5kg', 1);
$reply = vaReplies('va-a')[0] ?? '';
va(str_contains($reply, '店名／客戶：一葉茶屋') && str_contains($reply, '（C10）')
    && str_contains($reply, '送貨地址：' . $c10['address'] . '（預設地址）'), 'LINE 回覆：綁定客戶＋預設送貨地址');
// 合併草稿查不到的舊訊息（超過 2 天）也照綁定帶入
$db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at) VALUES (?, 'C22', 'workbench', NULL, NOW())
    ON DUPLICATE KEY UPDATE customer_id = 'C22'")->execute([lineSenderCode('U' . str_repeat('9', 31) . 'e')]);
@unlink(VA_REPLY_LOG);
$c22 = $db->query("SELECT address FROM customer_addresses WHERE customer_id = 'C22' AND is_default = 1")->fetchColumn();
vaSay('U' . str_repeat('9', 31) . 'e', 'va-late', '我要一箱高麗菜5kg', 60 * 24 * 3);
$late = vaReplies('va-late')[0] ?? '';
va(str_contains($late, '（C22）') && str_contains($late, '送貨地址：' . $c22 . '（預設地址）'),
    '超過合併時間的舊訊息：回覆仍帶綁定客戶與預設地址：' . $late);

// 3. 工作台：尚未預留的卡片帶出綁定客戶，地址簿預設排第一（前端預設選中）
[, $state] = vaApi();
$card = vaCard($state, $a);
va($card && $card['customer_id'] === 'C10' && !empty($card['customer_from_link']), '覆核卡：客戶由綁定帶入 C10');
$book = $state['customer_addresses']['C10'] ?? [];
va(($book[0]['address'] ?? null) === $c10['address'] && $book[0]['is_default'], '覆核卡：地址清單第一個是 C10 預設地址');

// 4. 預留：沒選地址 → 快照客戶預設地址；已預留清單帶地址（揀貨出貨顯示用）
$lines = array_values(array_filter($card['lines'], fn($l) => $l['sku_id']));
$payload = ['action' => 'reserve', 'source' => $a, 'customer_id' => 'C10', 'date' => (new DateTimeImmutable('+3 days'))->format('Y-m-d'),
    'lines' => array_map(fn($l) => ['sku' => $l['sku_id'], 'quantity' => $l['quantity'], 'weight' => $l['weight_kg']], $lines),
    'merged_sources' => array_column($card['merged_sources'] ?? [], 'source_id')];
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') {
    $prices = accountingPrices($db);
    $payload['pricing'] = ['expected_revision' => 0, 'operator' => '地址測試', 'lines' => array_map(fn($l) => ['sku_id' => $l['sku_id'],
        'basis' => $prices[$l['sku_id']]['basis'], 'unit_price' => $prices[$l['sku_id']]['unit_price'], 'default_price_id' => $prices[$l['sku_id']]['price_id']], $lines)];
}
[$code, $state, $raw] = vaApi($payload);
$order = array_values(array_filter($state['orders'] ?? [], fn($o) => $o['id'] === $a))[0] ?? null;
va($code === 200 && $order && $order['status'] === 'reserved' && $order['delivery_address'] === $c10['address']
    && $order['delivery_address_id'] === (int)$c10['address_id'], '預留：orders.delivery_address 快照 C10 預設地址：' . substr($raw, 0, 160));
$snap = $db->prepare('SELECT delivery_address FROM orders WHERE source_id = ?');
$snap->execute([$a]);
va($snap->fetchColumn() === $c10['address'], '資料庫 orders.delivery_address 已存快照');
// 地址改了，舊單快照不變
$db->prepare('UPDATE customer_addresses SET address = ? WHERE address_id = ?')->execute([$c10['address'] . '（改）', $c10['address_id']]);
$snap->execute([$a]);
va($snap->fetchColumn() === $c10['address'], '客戶地址改了，已預留訂單的地址快照不變');
$db->prepare('UPDATE customer_addresses SET address = ? WHERE address_id = ?')->execute([$c10['address'], $c10['address_id']]);

// 5. 訊息裡寫了地址：已有預設地址的客戶仍先帶預設，訊息地址只附註（yy 12/20 15:05）
va(orderReplyAddress('交大', '221新北市汐止區禾曦街99號3樓') === "221新北市汐止區禾曦街99號3樓（預設地址）\n（訊息內提到地址：交大；若要改送這裡，請回覆告知）", '回覆地址：預設優先＋附註訊息地址');
va(orderReplyAddress(null, 'X路1號') === 'X路1號（預設地址）' && orderReplyAddress('X路1號', 'X路1號') === 'X路1號（預設地址）', '回覆地址：沒寫或寫的就是預設 → 不附註');
va(orderReplyAddress('測試路1號', null) === '測試路1號' && orderReplyAddress('', null) === '待確認', '回覆地址：沒有預設才用訊息地址，都沒有待確認');
$u2 = 'U' . str_repeat('6', 31) . 'f';
$db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at) VALUES (?, 'C10', 'workbench', NULL, NOW())
    ON DUPLICATE KEY UPDATE customer_id = 'C10'")->execute([lineSenderCode($u2)]);
@unlink(VA_REPLY_LOG);
$f = vaSay($u2, 'va-form', "📝 訂購表單\n1. 廠商／店名：\n2. 訂購品項及數量：高麗菜5kg 1箱\n3. 希望到貨日期：\n4. 送貨地址：交大", 1);
$formReply = vaReplies('va-form')[0] ?? '';
va(str_contains($formReply, '送貨地址：' . $c10['address'] . '（預設地址）') && str_contains($formReply, '訊息內提到地址：交大'),
    'LINE 訂購表單寫「交大」：確認訊息顯示預設地址並附註：' . $formReply);
[, $state] = vaApi();
$card = vaCard($state, $f);
va($card && $card['customer_id'] === 'C10' && $card['delivery_address_text'] === '交大', '覆核卡：仍保留訊息地址當提示（前端預設選中客戶預設地址）');
// 6. 舊預留單補地址（migrations/017）：只補指定、地址空的訂單；已有地址不動；可重跑
// 交易內測試、最後 rollback，不影響後面的測試（DEMO-03／05 是種子訂單）
$db->beginTransaction();
$sql017 = str_replace("\r\n", "\n", (string)file_get_contents('/migrations/017-backfill-reserved-order-addresses.sql'));
$db->exec("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date, delivery_address)
    VALUES ('ORD-SRC-DEMO-05', 'SRC-DEMO-05', 'C02', 'LINE', '2026-11-30', 'reserved', '2026-12-31', NULL)
    ON DUPLICATE KEY UPDATE status = 'reserved', delivery_address = NULL, delivery_address_id = NULL, customer_id = 'C02'");
$db->exec("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date, delivery_address)
    VALUES ('ORD-SRC-DEMO-03', 'SRC-DEMO-03', 'C02', 'FAX', '2026-11-30', 'reserved', '2026-12-31', '既有手寫地址 1 號')
    ON DUPLICATE KEY UPDATE status = 'reserved', delivery_address = '既有手寫地址 1 號', delivery_address_id = NULL, customer_id = 'C02'");
$untouchedBefore = $db->query("SELECT order_id, delivery_address FROM orders WHERE order_id NOT IN ('ORD-SRC-DEMO-05') ORDER BY order_id")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach (schemaMigrationStatements($sql017) as $s) $db->exec($s);
$c02 = $db->query("SELECT address_id, address FROM customer_addresses WHERE customer_id = 'C02' AND is_default = 1")->fetch();
$row = $db->query("SELECT delivery_address_id, delivery_address FROM orders WHERE order_id = 'ORD-SRC-DEMO-05'")->fetch();
va((int)$row['delivery_address_id'] === (int)$c02['address_id'] && $row['delivery_address'] === $c02['address'], '017：沒有地址的指定預留單補上客戶預設地址');
$untouchedAfter = $db->query("SELECT order_id, delivery_address FROM orders WHERE order_id NOT IN ('ORD-SRC-DEMO-05') ORDER BY order_id")->fetchAll(PDO::FETCH_KEY_PAIR);
va($untouchedAfter === $untouchedBefore, '017：已有地址的（DEMO-03 手寫地址）與其他訂單都不動');
foreach (schemaMigrationStatements($sql017) as $s) $db->exec($s);
va($db->query("SELECT delivery_address FROM orders WHERE order_id = 'ORD-SRC-DEMO-05'")->fetchColumn() === $c02['address'], '017：重跑不變');
$db->rollBack();
