<?php
declare(strict_types=1);
// 在 web 容器內執行：接單待辦的「刪除」按鈕（api.php action=dismiss）。
// 舊資料庫沒有 dismissed_at 時自動補欄位；已預留／已出貨不能刪；刪除後不再出現在待辦，可重複送出。
require_once '/srv/workbench/public/workbench-bootstrap.php';

function expectDismiss(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function dismissPost(array $payload): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787', 'Origin: http://127.0.0.1:8787',
            'Content-Type: application/json']]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
}

$db = connectFarmDatabase();
foreach (['line_inbox', 'phone_inbox'] as $table) {
    $has = $db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = '$table' AND column_name = 'dismissed_at'")->fetchColumn();
    if ($has) $db->exec("ALTER TABLE $table DROP COLUMN dismissed_at");
}
$line = 'SRC-LINE-' . str_repeat('d', 26);
$reserved = 'SRC-LINE-' . str_repeat('e', 26);
$phone = 'SRC-PHONE-' . str_repeat('f', 24);
$db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, 'TESTSENDER01', ?, NOW())")
    ->execute(['dismiss-test-1', $line, '刪除驗證：高麗菜 2 箱']);
$db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, 'TESTSENDER01', ?, NOW())")
    ->execute(['dismiss-test-2', $reserved, '刪除驗證：已預留']);
$db->prepare("INSERT INTO phone_inbox (source_id, raw_text, call_date, received_at, review_note) VALUES (?, '刪除驗證電話：小白菜 1 袋', CURDATE(), NOW(), '')")
    ->execute([$phone]);
$customer = $db->query("SELECT customer_id FROM customers ORDER BY customer_id LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
    VALUES (?, ?, ?, 'LINE', CURDATE(), 'reserved', CURDATE())")->execute(['ORD-' . $reserved, $reserved, $customer]);

$ids = static fn(array $state): array => array_merge(array_column($state['line_sources'], 'source_id'),
    array_column($state['phone_sources'], 'source_id'));
[$code, $state] = dismissPost(['action' => 'dismiss', 'source' => $line]);
expectDismiss($code === 200 && !in_array($line, $ids($state), true), '刪除 LINE 待辦（舊資料庫自動補 dismissed_at）');
expectDismiss(in_array($phone, $ids($state), true) && in_array($reserved, $ids($state), true), '其他待辦不受影響');
[$code] = dismissPost(['action' => 'dismiss', 'source' => $line]);
expectDismiss($code === 200, '重複刪除同一筆不報錯');
[$code, $state] = dismissPost(['action' => 'dismiss', 'source' => $phone]);
expectDismiss($code === 200 && !in_array($phone, $ids($state), true), '刪除電話待辦');
[$code, $error] = dismissPost(['action' => 'dismiss', 'source' => $reserved]);
expectDismiss($code === 422 && str_contains($error['error'] ?? '', '已預留'), '已預留的訂單不能刪');
$db->exec("DROP TABLE IF EXISTS demo_dismissed");
[$code, $state] = dismissPost(['action' => 'dismiss', 'source' => 'SRC-DEMO-05']);
expectDismiss($code === 200 && in_array('SRC-DEMO-05', $state['dismissed_demo'] ?? [], true), '刪除示範單（自動建 demo_dismissed）');
[$code, $state] = dismissPost(['action' => 'dismiss', 'source' => 'SRC-DEMO-02']);
expectDismiss($code === 200 && in_array('SRC-DEMO-02', $state['dismissed_demo'] ?? [], true), '刪除電話改單示範');
$db->prepare("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
    VALUES ('ORD-SRC-DEMO-04', 'SRC-DEMO-04', ?, 'LINE', '2026-11-30', 'reserved', '2026-12-01')
    ON DUPLICATE KEY UPDATE status = 'reserved'")->execute([$customer]);
[$code] = dismissPost(['action' => 'dismiss', 'source' => 'SRC-DEMO-04']);
expectDismiss($code === 422, '已預留的示範單不能刪');
$db->exec("DELETE FROM order_lines WHERE order_id = 'ORD-SRC-DEMO-04'");
$db->exec("DELETE FROM orders WHERE order_id = 'ORD-SRC-DEMO-04'");
[$code, $state] = dismissPost(['action' => 'dismiss', 'source' => $phone]);
$trashIds = array_column($state['trash'] ?? [], 'source_id');
expectDismiss(in_array($phone, $trashIds, true) && in_array($line, $trashIds, true) && in_array('SRC-DEMO-05', $trashIds, true), '垃圾桶列出被刪的 LINE／電話／示範單');
[$code, $state] = dismissPost(['action' => 'restore', 'source' => $phone]);
expectDismiss($code === 200 && in_array($phone, $ids($state), true) && !in_array($phone, array_column($state['trash'], 'source_id'), true), '復原電話待辦');
[$code, $state] = dismissPost(['action' => 'restore', 'source' => 'SRC-DEMO-05']);
expectDismiss($code === 200 && !in_array('SRC-DEMO-05', $state['dismissed_demo'], true), '復原示範單');
[$code] = dismissPost(['action' => 'restore', 'source' => 'SRC-DEMO-05']);
expectDismiss($code === 422, '沒在垃圾桶的不能復原');
$db->exec("DELETE FROM demo_dismissed");
[$code] = dismissPost(['action' => 'dismiss', 'source' => 'SRC-DEMO-99']);
expectDismiss($code === 422, '不存在的來源不能刪');
$row = $db->prepare("SELECT raw_text, dismissed_at FROM line_inbox WHERE source_id = ?");
$row->execute([$line]);
$row = $row->fetch();
expectDismiss($row && $row['dismissed_at'] !== null && $row['raw_text'] === '刪除驗證：高麗菜 2 箱', '原始訊息保留，只標記刪除');
$db->prepare("DELETE FROM orders WHERE order_id = ?")->execute(['ORD-' . $reserved]);
