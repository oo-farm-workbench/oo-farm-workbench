<?php
declare(strict_types=1);
// 第二階段（在 web 容器內執行，假 LINE，不連正式 LINE）：
// LINE 回覆辨識內容與「確認」、同一位客戶連續訊息合併成一筆草稿／拆開、送貨地址、付款條件、收款帳戶、月銷售報表。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/order-drafts.php';
require_once '/srv/workbench/lib/line-customer.php';
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') require_once '/srv/workbench/lib/accounting.php';
const P2_REPLY_LOG = '/tmp/line-reply-calls.log';

function p2(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function p2Api(?array $payload = null, string $query = ''): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')) . $query);
    $headers = ['Host: 127.0.0.1:8787'];
    if ($payload !== null) {
        $headers = array_merge($headers, ['Origin: http://127.0.0.1:8787', 'Content-Type: application/json']);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true), $body];
}
function p2Say(string $user, string $id, string $text, int $minutesAgo = 0): string {
    $payload = json_encode(['events' => [['type' => 'message', 'timestamp' => (int)((microtime(true) - $minutesAgo * 60) * 1000),
        'source' => ['type' => 'user', 'userId' => $user], 'replyToken' => 'p2-' . $id,
        'message' => ['type' => 'text', 'id' => $id, 'text' => $text]]]], JSON_UNESCAPED_UNICODE);
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json',
            'X-Line-Signature: ' . base64_encode(hash_hmac('sha256', $payload, 'test-channel-secret', true))]]);
    curl_exec($curl);
    p2(curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200, 'webhook ' . $id);
    return 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26);
}
function p2Replies(string $id): array {
    $found = [];
    foreach (is_file(P2_REPLY_LOG) ? file(P2_REPLY_LOG, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $row = json_decode($line, true);
        if (($row['token'] ?? null) === 'p2-' . $id) $found[] = $row['text'];
    }
    return $found;
}
function p2Card(array $state, string $source): ?array {
    foreach ($state['line_sources'] as $row) if ($row['source_id'] === $source) return $row;
    return null;
}
function p2Pricing(PDO $db, array $skus): ?array {
    if (getenv('OO_FARM_ACCOUNTING_ENABLED') !== '1') return null;
    $prices = accountingPrices($db);
    return ['expected_revision' => 0, 'operator' => '第二階段測試', 'lines' => array_map(fn($sku) => ['sku_id' => $sku,
        'basis' => $prices[$sku]['basis'], 'unit_price' => $prices[$sku]['unit_price'], 'default_price_id' => $prices[$sku]['price_id']], $skus)];
}

p2(orderDraftSimpleDate('我要12/25收到', '2026-12-17 17:24:23') === '2026-12-25', '交期備援：12/25');
p2(orderDraftSimpleDate('1月3日送', '2026-12-28 09:00:00') === '2027-01-03', '交期備援：跨年 1月3日 → 隔年');
p2(orderDraftSimpleDate('13/40', '2026-12-28 09:00:00') === null && orderConfirmWord('確認！') && orderConfirmWord('ＯＫ') && !orderConfirmWord('確認一下價格'), '交期備援與「確認」判斷的邊界');

$db = connectFarmDatabase();
$user = 'U' . str_repeat('2', 31) . 'a';
$sender = lineSenderCode($user);

// 準備：青禾廚房 C03 兩個送貨地址（第二個設預設），這個 LINE 帳號綁定 C03
[$code, $state] = p2Api(['action' => 'address', 'op' => 'add', 'customer_id' => 'C03', 'label' => '總店', 'address' => '新竹市東區大學路 1 號']);
p2($code === 200 && count($state['customer_addresses']['C03']) === 1 && $state['customer_addresses']['C03'][0]['is_default'], '第一個地址自動成為預設');
[$code, $state] = p2Api(['action' => 'address', 'op' => 'add', 'customer_id' => 'C03', 'label' => '中央廚房', 'address' => '新竹市東區光復路二段 101 號', 'is_default' => true]);
$book = $state['customer_addresses']['C03'];
p2($code === 200 && count($book) === 2 && $book[0]['label'] === '中央廚房' && $book[0]['is_default'] && !$book[1]['is_default'], '新增第二個地址並改成預設（預設排第一）');
$defaultAddress = $book[0];
$otherAddress = $book[1];
[$code] = p2Api(['action' => 'address', 'op' => 'add', 'customer_id' => 'C03', 'address' => '']);
p2($code === 422, '地址空白會擋');
[, $state] = p2Api(['action' => 'address', 'op' => 'add', 'customer_id' => 'C04', 'address' => '木棉食堂測試地址']);
$foreignAddress = $state['customer_addresses']['C04'][0]['address_id'];
lineCustomerTablesReady($db, true);
$db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at) VALUES (?, 'C03', 'workbench', NULL, NOW())
    ON DUPLICATE KEY UPDATE customer_id = 'C03'")->execute([$sender]);
@unlink(P2_REPLY_LOG);

// 1. 訂購訊息：reply 辨識內容，欄位辨識不到寫「待確認」
$a = p2Say($user, 'p2-a', '我要一箱高麗菜5kg', 6);
$reply = p2Replies('p2-a')[0] ?? '';
p2(str_contains($reply, '目前辨識內容如下') && str_contains($reply, '店名／客戶：青禾廚房（C03）')
    && str_contains($reply, '高麗菜 5 kg／箱 × 1 箱') && str_contains($reply, '交貨日：待確認')
    && str_contains($reply, '送貨地址：新竹市東區光復路二段 101 號（預設地址）') && str_contains($reply, '回覆「確認」'), 'LINE 回覆辨識內容（客戶、品項規格數量、待確認交期、預設地址）');
p2Say($user, 'p2-a', '我要一箱高麗菜5kg', 6);
p2(count(p2Replies('p2-a')) === 1, 'LINE 重送同一則不重複回覆');

// 2. 連續訊息合併：追加品項、修正數量、補交期
$b = p2Say($user, 'p2-b', '再追加兩箱洋蔥', 4);
$replyB = p2Replies('p2-b')[0] ?? '';
p2(str_contains($replyB, '已合併您剛才的 2 則訊息') && str_contains($replyB, '高麗菜') && str_contains($replyB, '洋蔥'), '追加品項：回覆合併後的內容');
$c = p2Say($user, 'p2-c', '高麗菜5公斤裝改3箱', 3);
$d = p2Say($user, 'p2-d', '交期12/26，送貨地址：新竹市北區測試路 9 號', 2);
$menu = p2Say($user, 'p2-menu', '菜單', 2);
// 「菜單」只回價目表圖片（tests/line-price-list.php；第一則是圖片，沒有文字），不回訂購確認
p2(p2Replies('p2-menu') === [null], '選單字樣只回價目表、不回訂購確認、不併入');
[, $state] = p2Api();
$card = p2Card($state, $a);
$qty = $card ? array_column(array_map(fn($l) => [$l['sku_id'], (float)$l['quantity']], $card['lines']), 1, 0) : [];
p2($card && $card['merged_count'] === 4 && !p2Card($state, $b) && !p2Card($state, $c) && !p2Card($state, $d), '同一位客戶 4 則訊息合併成一筆待覆核（不重複列出）');
p2(($qty['SKU-A'] ?? null) === 3.0 && count(array_filter(array_keys($qty), fn($s) => $s && $s !== 'SKU-A')) === 1, '合併結果：高麗菜改成 3 箱、加一個洋蔥品項');
p2(str_ends_with((string)$card['date'], '-12-26') && $card['delivery_address_text'] === '新竹市北區測試路 9 號', '合併結果：補上交期與訊息裡的送貨地址');
p2(in_array($menu, array_column($state['filtered'], 'source_id'), true), '「菜單」仍在過濾區');

// 3. 客戶回「確認」→ 覆核卡標示客戶已確認；之後又修正 → 提示
p2Say($user, 'p2-ok', '確認', 1);
p2(str_starts_with(p2Replies('p2-ok')[0] ?? '', '已收到您的確認'), '客戶回「確認」：回覆已收到確認');
[, $state] = p2Api();
$card = p2Card($state, $a);
p2($card && $card['customer_confirmed_at'] && !$card['changed_after_confirm'], '覆核卡標示「客戶已確認」');
p2Say($user, 'p2-ok', '確認', 1);
p2(count(p2Replies('p2-ok')) === 1, '重送「確認」不重複回覆');
$e = p2Say($user, 'p2-e', '洋蔥改1箱', 0);
[, $state] = p2Api();
$card = p2Card($state, $a);
p2($card && $card['merged_count'] === 5 && $card['changed_after_confirm'], '確認後又修正：提示「客戶確認後有修正」');

// 4. 手動拆開與改回合併
[$code, $state] = p2Api(['action' => 'draft_split', 'source' => $d]);
p2($code === 200 && p2Card($state, $a)['merged_count'] === 3 && (p2Card($state, $d)['merged_count'] ?? 0) === 2, '從第 4 則拆開：變成兩筆（3 則＋2 則）');
[$code, $state] = p2Api(['action' => 'draft_unsplit', 'source' => $d]);
p2($code === 200 && p2Card($state, $a)['merged_count'] === 5, '改回合併');

// 5. 合併時間設定：0＝不合併
[$code, $state] = p2Api(['action' => 'draft_window', 'minutes' => 0]);
p2($code === 200 && $state['draft_merge_minutes'] === 0 && p2Card($state, $b) && !isset(p2Card($state, $a)['merged_count']), '合併時間設 0：每則各自一筆');
[$code] = p2Api(['action' => 'draft_window', 'minutes' => 2000]);
p2($code === 422, '合併時間超過 1440 會擋');
[, $state] = p2Api(['action' => 'draft_window', 'minutes' => 30]);
p2($state['draft_merge_minutes'] === 30 && p2Card($state, $a)['merged_count'] === 5, '改回 30 分鐘又合併');

// 6. 預留：合併的訊息一起記住；沒選地址用客戶預設地址
$card = p2Card($state, $a);
$lines = array_values(array_filter($card['lines'], fn($l) => $l['sku_id']));
$payload = ['action' => 'reserve', 'source' => $a, 'customer_id' => 'C03', 'date' => $card['date'],
    'lines' => array_map(fn($l) => ['sku' => $l['sku_id'], 'quantity' => $l['quantity'], 'weight' => $l['weight_kg']], $lines),
    'merged_sources' => array_column($card['merged_sources'], 'source_id')];
if ($pricing = p2Pricing($db, array_column($lines, 'sku_id'))) $payload['pricing'] = $pricing;
[$code, $state, $raw] = p2Api($payload + ['delivery_address_id' => $foreignAddress]);
p2($code === 422 && str_contains($state['error'] ?? '', '不屬於這位客戶'), '選別的客戶的地址會擋');
[$code, $state, $raw] = p2Api($payload);
$order = array_values(array_filter($state['orders'], fn($o) => $o['id'] === $a))[0] ?? null;
p2($code === 200 && $order && $order['status'] === 'reserved' && $order['delivery_address'] === $defaultAddress['address']
    && $order['delivery_address_id'] === $defaultAddress['address_id'], '預留：沒選地址用客戶預設地址：' . substr($raw, 0, 120));
$card = p2Card($state, $a);
p2(!p2Card($state, $b) && !p2Card($state, $e) && ($card['merged_count'] ?? 0) === 5, '預留後合併的訊息不再單獨出現，卡片仍可展開 5 則原文');
[$code, $state] = p2Api(['delivery_address_id' => $otherAddress['address_id']] + $payload);
$order = array_values(array_filter($state['orders'], fn($o) => $o['id'] === $a))[0];
p2($code === 200 && $order['delivery_address'] === $otherAddress['address'], '更新預留：改選另一個地址');
[$code, $state] = p2Api(['delivery_address' => '手動輸入 臨時地址 5 號'] + $payload);
$order = array_values(array_filter($state['orders'], fn($o) => $o['id'] === $a))[0];
p2($code === 200 && $order['delivery_address'] === '手動輸入 臨時地址 5 號' && $order['delivery_address_id'] === null, '手動輸入地址');

// 7. 已預留後再傳的訊息：新的一筆，不併進已預留的單
$f = p2Say($user, 'p2-f', '明天再一箱小白菜', 0);
[, $state] = p2Api();
p2(p2Card($state, $f) && !isset(p2Card($state, $f)['merged_count']), '已預留後的新訊息變成新的一筆');

// 8. 付款條件與收款帳戶
[$code, $state] = p2Api(['action' => 'payment_terms', 'customer_id' => 'C03', 'payment_method' => 'monthly', 'credit_days' => 30, 'closing_day' => 25, 'note' => '月底對帳']);
p2($code === 200 && $state['payment_terms']['C03']['payment_method'] === 'monthly' && $state['payment_terms']['C03']['credit_days'] === 30
    && $state['payment_terms']['C03']['closing_day'] === 25, '客戶付款方式：月結 30 天、25 日結帳');
[$code] = p2Api(['action' => 'payment_terms', 'customer_id' => 'C03', 'payment_method' => 'bitcoin']);
p2($code === 422, '付款方式無效會擋');
[$code, $state] = p2Api(['action' => 'bank_account', 'op' => 'add', 'bank_name' => '臺灣銀行', 'bank_code' => '004', 'branch' => '新竹分行',
    'account_name' => 'OOO農產有限公司', 'account_no' => '012-345-678901']);
p2($code === 200 && count($state['bank_accounts']) >= 1 && $state['bank_accounts'][0]['is_default'], '新增收款帳戶（第一個為預設）');
[$code] = p2Api(['action' => 'bank_account', 'op' => 'add', 'bank_name' => 'X', 'account_name' => 'Y', 'account_no' => 'abc']);
p2($code === 422, '帳號格式錯誤會擋');
[, $state] = p2Api(['action' => 'bank_account', 'op' => 'add', 'bank_name' => '郵局', 'account_name' => 'OOO農產', 'account_no' => '70012345678901', 'is_default' => true]);
p2($state['bank_accounts'][0]['bank_name'] === '郵局' && count(array_filter($state['bank_accounts'], fn($x) => $x['is_default'])) === 1, '改預設收款帳戶（只有一個預設）');
[, $state] = p2Api(['action' => 'bank_account', 'op' => 'delete', 'account_id' => $state['bank_accounts'][0]['account_id']]);
p2(count(array_filter($state['bank_accounts'], fn($x) => $x['is_default'])) === 1, '刪除預設帳戶後自動補一個預設');

// 9. 月銷售：已出貨的舊單（2026-08），設定售價後金額＝數量×售價
if (!$db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'unit_price'")->fetchColumn()) {
    [$code, $report] = p2Api(null, '?sales_report=2026-08');
    p2($code === 200 && $report['totals']['unpriced_lines'] > 0 && $report['totals']['amount'] == 0, '月銷售：舊資料庫沒有售價欄位也能查（全部未定價）');
    $db->exec('ALTER TABLE products ADD COLUMN unit_price DECIMAL(12,2) NULL DEFAULT NULL');
}
$sku = $db->query("SELECT l.sku_id FROM orders o JOIN order_lines l USING(order_id) JOIN products p USING(sku_id)
    WHERE o.status = 'shipped' AND o.delivery_date LIKE '2026-08%' AND p.conversion_mode = 'fixed' LIMIT 1")->fetchColumn();
$oldPrice = $db->query("SELECT unit_price FROM products WHERE sku_id = " . $db->quote($sku))->fetchColumn();
$db->prepare('UPDATE products SET unit_price = 100 WHERE sku_id = ?')->execute([$sku]);
[$code, $report] = p2Api(null, '?sales_report=2026-08');
$rowsForSku = array_filter($report['rows'] ?? [], fn($r) => $r['sku_id'] === $sku && !$r['estimate']);
$expected = 0.0;
foreach ($rowsForSku as $r) $expected += $r['quantity'] * 100;
p2($code === 200 && $rowsForSku && abs(array_sum(array_column($rowsForSku, 'amount')) - $expected) < 0.01 && $report['totals']['customers'] > 0,
    '月銷售：月份×客戶×品項，金額＝數量×售價（' . count($report['rows']) . ' 列）');
p2(array_sum(array_column($report['customers'], 'amount')) - $report['totals']['amount'] < 0.01, '月銷售：依客戶合計＝總額');
[$code, , $csv] = p2Api(null, '?sales_report=2026-08&format=csv');
p2($code === 200 && str_starts_with($csv, "\xEF\xBB\xBF月份,客戶代碼") && substr_count($csv, "\n") === count($report['rows']) + 2, '月銷售匯出 CSV（含 BOM、表頭、合計列）');
[$code] = p2Api(null, '?sales_report=2026-13');
p2($code === 422, '月份格式錯誤會擋');
[, $withReserved] = p2Api(null, '?sales_report=' . substr((string)$order['date'], 0, 7) . '&reserved=1');
p2((bool)array_filter($withReserved['rows'], fn($r) => $r['estimate'] && $r['customer_id'] === 'C03'), '勾選含已預留：列出預估');
$db->prepare('UPDATE products SET unit_price = ? WHERE sku_id = ?')->execute([$oldPrice === false ? null : $oldPrice, $sku]);

// 10. 只寫品名＋數量（多種規格）→ 自動回覆問規格附價格；客戶回「大箱」併進同一張再回確認內容
$db->exec("UPDATE products SET unit_price = 150 WHERE sku_id = 'SKU-A'");
$db->exec("UPDATE products SET unit_price = 90 WHERE sku_id = 'SKU-B'");
$specUser = 'U' . str_repeat('5', 32);
$s1 = p2Say($specUser, 'sp-1', '高麗菜 3', 3);
$ask = p2Replies('sp-1')[0] ?? '';
$prices = orderDraftPrices($db);
p2(str_contains($ask, '1. 高麗菜（規格待選） × 3 箱') && str_contains($ask, '請問以下品項要哪一種規格')
    && str_contains($ask, '① 5 kg／箱　' . $prices['SKU-A']) && str_contains($ask, '② 3 kg／箱　' . $prices['SKU-B']), '「高麗菜 3」：reply 詢問規格並附售價');
echo "---- 假 LINE 詢問規格回覆 ----\n{$ask}\n----\n";
$s2 = p2Say($specUser, 'sp-2', '大箱', 1);
$after = p2Replies('sp-2')[0] ?? '';
p2(str_contains($after, '高麗菜 5 kg／箱 × 3 箱') && !str_contains($after, '請問以下品項') && str_contains($after, '回覆「確認」'), '回「大箱」：併進同一張並回覆確認內容');
[, $state] = p2Api();
$card = p2Card($state, $s1);
p2($card && $card['merged_count'] === 2 && $card['lines'][0]['sku_id'] === 'SKU-A' && (float)$card['lines'][0]['quantity'] === 3.0
    && !p2Card($state, $s2) && !in_array($s2, array_column($state['filtered'], 'source_id'), true), '覆核卡：一張，5 kg／箱 × 3（「大箱」沒被過濾、沒另開卡）');
$lonely = p2Say('U' . str_repeat('6', 32), 'sp-3', '大箱', 0);
[, $state] = p2Api();
p2(!p2Replies('sp-3') && in_array($lonely, array_column($state['filtered'], 'source_id'), true), '沒被問過規格的人回「大箱」：不回覆、照樣過濾');
$s4 = p2Say('U' . str_repeat('7', 32), 'sp-4', '菠菜兩個', 0);
$single = p2Replies('sp-4')[0] ?? '';
p2(str_contains($single, '菠菜 ') && str_contains($single, '× 2 箱') && !str_contains($single, '請問以下品項'), '「菠菜兩個」主檔只有一種規格：直接帶入，不問規格');

// 11. 不同交貨日的連續訊息拆成兩張；回覆分兩筆列出，「確認」兩筆一起確認
$dateUser = 'U' . str_repeat('8', 32);
$d1 = p2Say($dateUser, 'dt-1', '12/23 高麗菜5公斤裝2箱', 4);
$d2 = p2Say($dateUser, 'dt-2', '12/25 菠菜1箱', 3);
$two = p2Replies('dt-2')[0] ?? '';
p2(str_contains($two, '分成 2 筆訂單') && str_contains($two, '【第 1 筆】交貨日：') && str_contains($two, '-12-23') && str_contains($two, '-12-25')
    && str_contains($two, '高麗菜 5 kg／箱 × 2 箱') && str_contains($two, '× 1 箱'), '不同交貨日：回覆分兩筆列出');
echo "---- 假 LINE 拆兩筆回覆 ----\n{$two}\n----\n";
[, $state] = p2Api();
$c1 = p2Card($state, $d1);
$c2 = p2Card($state, $d2);
p2($c1 && $c2 && str_ends_with((string)$c1['date'], '-12-23') && str_ends_with((string)$c2['date'], '-12-25')
    && $c1['lines'][0]['sku_id'] === 'SKU-A' && count($c1['lines']) === 1 && count($c2['lines']) === 1, '覆核：兩張卡、各自交期與品項');
p2Say($dateUser, 'dt-ok', '確認', 1);
[, $state] = p2Api();
p2(!empty(p2Card($state, $d1)['customer_confirmed_at']) && !empty(p2Card($state, $d2)['customer_confirmed_at']), '客戶回「確認」：兩張一起標示已確認');
$d3 = p2Say($dateUser, 'dt-3', '再加玉米筍2袋', 0);
[, $state] = p2Api();
p2(count(p2Card($state, $d2)['lines'] ?? []) === 2 && !p2Card($state, $d3) && count(p2Card($state, $d1)['lines']) === 1, '後一則沒寫日期：併進最近那張（12/25）');
foreach (['sp-1', 'sp-2', 'sp-3', 'sp-4', 'dt-1', 'dt-2', 'dt-ok', 'dt-3'] as $id) {
    $db->prepare('UPDATE line_inbox SET dismissed_at = NOW() WHERE message_id = ?')->execute([$id]);
}

// 清理：取消測試訂單、刪測試訊息
$db->prepare("UPDATE orders SET status = 'cancelled' WHERE source_id = ?")->execute([$a]);
foreach (['p2-a', 'p2-b', 'p2-c', 'p2-d', 'p2-e', 'p2-f', 'p2-menu', 'p2-ok'] as $id) {
    $db->prepare('UPDATE line_inbox SET dismissed_at = NOW() WHERE message_id = ?')->execute([$id]);
}
