<?php
declare(strict_types=1);
// 在 web 容器內執行：接單待辦關鍵字過濾（菜單、價目表、測試…），放回待辦、改關鍵字、舊資料庫用預設關鍵字。
require_once '/srv/workbench/public/workbench-bootstrap.php';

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

$db = connectFarmDatabase();
$db->exec("DROP TABLE IF EXISTS inbox_filter_keywords");
$db->exec("DROP TABLE IF EXISTS inbox_filter_keep");
$add = $db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, 'aaaaaaaaaaaa', ?, NOW())");
$menu = 'SRC-LINE-' . str_repeat('1', 26);
$test = 'SRC-LINE-' . str_repeat('2', 26);
$order = 'SRC-LINE-' . str_repeat('3', 26);
$plain = 'SRC-LINE-' . str_repeat('4', 26);
$add->execute(['filter-1', $menu, '請問有菜單嗎？']);
$add->execute(['filter-2', $test, 'TEST 測試一下']);
$add->execute(['filter-3', $order, '測試：明天高麗菜5公斤裝兩箱']);
$add->execute(['filter-4', $plain, '明天要小白菜']);
$ids = fn(array $s) => array_column($s['line_sources'], 'source_id');
$filteredIds = fn(array $s) => array_column($s['filtered'], 'source_id');

[, $state] = filterApi();
expectFilter(!in_array($menu, $ids($state), true) && in_array($menu, $filteredIds($state), true), '含「菜單」的訊息改放已過濾');
expectFilter(in_array($test, $filteredIds($state), true), '全形／大小寫 TEST 也會過濾');
expectFilter(in_array($order, $ids($state), true), '有商品＋數量的訂單即使含「測試」也留在待辦');
expectFilter(in_array($plain, $ids($state), true), '一般訊息照常在待辦');
expectFilter(in_array('價目表', $state['filter_keywords'], true), '舊資料庫用預設關鍵字');
$row = array_values(array_filter($state['filtered'], fn($f) => $f['source_id'] === $menu))[0];
expectFilter($row['keyword'] === '菜單', '記錄命中的關鍵字');

[$code, $state] = filterApi(['action' => 'filter_keep', 'source' => $menu]);
expectFilter($code === 200 && in_array($menu, $ids($state), true) && !in_array($menu, $filteredIds($state), true), '放回待辦');
[$code, $state] = filterApi(['action' => 'filter_keywords', 'keywords' => '價目表, 小白菜、 試吃']);
expectFilter($code === 200 && $state['filter_keywords'] === ['價目表', '小白菜', '試吃'], '修改關鍵字');
expectFilter(in_array($test, $ids($state), true) && in_array($plain, $filteredIds($state), true), '改關鍵字後立即重新過濾');
[$code] = filterApi(['action' => 'filter_keywords', 'keywords' => str_repeat('長', 21)]);
expectFilter($code === 422, '關鍵字太長會擋');
[$code] = filterApi(['action' => 'filter_keep', 'source' => 'SRC-DEMO-01']);
expectFilter($code === 422, '示範單不能用放回待辦');

$db->exec("DELETE FROM line_inbox WHERE message_id IN ('filter-1','filter-2','filter-3','filter-4')");
$db->exec("DROP TABLE IF EXISTS inbox_filter_keywords");
$db->exec("DROP TABLE IF EXISTS inbox_filter_keep");
