<?php
declare(strict_types=1);
// 在 web 容器內執行：接單待辦過濾——沒有商品／數量／交期／改單訊號的訊息（rich menu、寒暄、詢價、綁定回覆、關鍵字）
// 改放已過濾；真正的訂單（品項、數量、改單、取消、追加）絕不濾掉；放回待辦、改關鍵字、舊資料庫用預設關鍵字。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/inbox-filter.php';

function expectFilter(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function filterApi(?array $payload = null): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    $headers = ['Host: 127.0.0.1:8787'];
    if ($payload !== null) {
        $headers = array_merge($headers, ['Origin: http://127.0.0.1:8787', 'Content-Type: application/json']);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
}

// 純函式：訂單訊號判斷（不需資料庫）
$products = ['高麗菜', '小白菜', '番茄', '洋蔥', '大蒜', '菠菜'];
foreach (['我要12/25收到' => 'date', '我要小白菜' => 'product_name', '我要一袋蕃茄' => 'quantity_text',
    '剛剛那筆改三箱' => 'quantity_text', '取消剛剛的訂單' => 'change', '再追加一箱洋蔥' => 'product_name',
    '明天送' => 'date', '照舊' => 'change', '我要下單' => 'order_intent', '５ｋｇ' => 'quantity_text'] as $text => $signal) {
    expectFilter(inboxFilterOrderSignal($text, [], $products) === $signal, "訂單訊號「{$text}」= {$signal}");
}
foreach (['嗨', '謝謝', '好的', '查詢訂單', '服務店面', '訂購須知', '價目表', '請問營業時間到幾點', '多少錢？', '你好～', ''] as $text) {
    expectFilter(inboxFilterOrderSignal($text, [], $products) === null, "沒有訂單訊號「{$text}」");
}
expectFilter(inboxFilterOrderSignal('請問有賣', [['sku_id' => 'SKU-A', 'quantity' => null]], []) === 'product', '擷取到商品就算訂單訊號');
expectFilter(inboxFilterOrderSignal('一袋', [['sku_id' => null, 'quantity' => 1]], []) === 'quantity', '擷取到數量就算訂單訊號');
$customers = [['customer_id' => 'C03', 'display_name' => '青禾廚房（虛構）'], ['customer_id' => 'C04', 'display_name' => '木棉食堂（虛構）']];
foreach (['C04', 'c03', '青禾', '「木棉食堂」', '青禾廚房 C03'] as $text) {
    expectFilter(inboxFilterIsBindingReply($text, $customers), "綁定回覆「{$text}」");
}
expectFilter(!inboxFilterIsBindingReply('我要青禾的菜', $customers), '店名夾在句子裡不算綁定回覆');

$db = connectFarmDatabase();
$db->exec("DROP TABLE IF EXISTS inbox_filter_keywords");
$db->exec("DROP TABLE IF EXISTS inbox_filter_keep");
// 每則用不同的 LINE 聯絡代碼，避免同一位客戶連續訊息被合併成一筆草稿（合併另有 tests/phase2-drafts.php）
$add = $db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, ?, ?, NOW())");
$cases = [
    // [訊息, 預期：keep／keyword／binding_reply／no_order]
    'menu' => ['請問有菜單嗎？', 'keyword'],
    'test' => ['TEST 測試一下', 'keyword'],
    'order' => ['測試：明天高麗菜5公斤裝兩箱', 'keep'],
    'plain' => ['明天要小白菜', 'keep'],
    'rich1' => ['查詢訂單', 'keyword'],
    'rich2' => ['服務店面', 'keyword'],
    'rich3' => ['訂購須知', 'keyword'],
    'hi' => ['嗨', 'no_order'],
    'thanks' => ['謝謝你們～', 'no_order'],
    'ask' => ['請問營業時間到幾點', 'no_order'],
    'bind1' => ['C04', 'binding_reply'],
    'bind2' => ['青禾', 'binding_reply'],
    'date' => ['我要12/25收到', 'keep'],
    'product' => ['我要小白菜', 'keep'],
    'qty' => ['我要一袋大蕃茄 越大越好', 'keep'],
    'change' => ['剛剛LINE那筆高麗菜5公斤裝改三箱，交期照舊', 'keep'],
    'cancel' => ['取消剛剛的訂單', 'keep'],
    'add' => ['再追加一箱洋蔥', 'keep'],
    'form' => ["好～這裡是 OOO 農產接單平台 🍎\n麻煩您回覆「店名」或「客戶代碼」\n📝 訂購表單\n1. 廠商／店名：青禾\n2. 訂購品項及數量：大蒜\n3. 希望到貨日期：12/30", 'keep'],
];
$ids = [];
$i = 0;
foreach ($cases as $key => [$text]) {
    $ids[$key] = 'SRC-LINE-' . substr(hash('sha256', 'filter-' . $key), 0, 26);
    $add->execute(['filter-' . $key, $ids[$key], substr(hash('sha256', 'sender-' . $key), 0, 12), $text]);
}
$queueIds = fn(array $s) => array_column($s['line_sources'], 'source_id');
$filteredBy = fn(array $s) => array_column($s['filtered'], null, 'source_id');

[, $state] = filterApi();
$filtered = $filteredBy($state);
foreach ($cases as $key => [$text, $expect]) {
    $id = $ids[$key];
    if ($expect === 'keep') {
        expectFilter(in_array($id, $queueIds($state), true) && !isset($filtered[$id]), "留在待辦：{$text}");
    } else {
        expectFilter(!in_array($id, $queueIds($state), true) && ($filtered[$id]['rule'] ?? null) === $expect, "過濾（{$expect}）：{$text}");
    }
}
expectFilter(in_array('價目表', $state['filter_keywords'], true) && in_array('查詢訂單', $state['filter_keywords'], true), '舊資料庫用預設關鍵字（含 rich menu 字樣）');
expectFilter($filtered[$ids['menu']]['keyword'] === '菜單', '記錄命中的關鍵字');
expectFilter($filtered[$ids['hi']]['keyword'] === '沒有商品或數量', '非關鍵字過濾顯示原因');

[$code, $state] = filterApi(['action' => 'filter_keep', 'source' => $ids['menu']]);
expectFilter($code === 200 && in_array($ids['menu'], $queueIds($state), true) && !isset($filteredBy($state)[$ids['menu']]), '放回待辦');
[$code, $state] = filterApi(['action' => 'filter_keep', 'source' => $ids['hi']]);
expectFilter($code === 200 && in_array($ids['hi'], $queueIds($state), true), '沒有商品的寒暄也能放回待辦');
[$code, $state] = filterApi(['action' => 'filter_keywords', 'keywords' => '價目表, 小白菜、 試吃']);
expectFilter($code === 200 && $state['filter_keywords'] === ['價目表', '小白菜', '試吃'], '修改關鍵字');
$filtered = $filteredBy($state);
expectFilter(($filtered[$ids['test']]['rule'] ?? null) === 'no_order' && ($filtered[$ids['rich1']]['rule'] ?? null) === 'no_order',
    '改關鍵字後立即重新判斷（拿掉的關鍵字改用「沒有商品或數量」）');
expectFilter(in_array($ids['plain'], $queueIds($state), true), '關鍵字是商品名時，有商品的訊息仍留在待辦');
[$code] = filterApi(['action' => 'filter_keywords', 'keywords' => str_repeat('長', 21)]);
expectFilter($code === 422, '關鍵字太長會擋');
[$code] = filterApi(['action' => 'filter_keep', 'source' => 'SRC-DEMO-01']);
expectFilter($code === 422, '示範單不能用放回待辦');

$cleanup = $db->prepare("DELETE FROM line_inbox WHERE message_id = ?");
foreach (array_keys($cases) as $key) $cleanup->execute(['filter-' . $key]);
$db->exec("DROP TABLE IF EXISTS inbox_filter_keywords");
$db->exec("DROP TABLE IF EXISTS inbox_filter_keep");
