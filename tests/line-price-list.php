<?php
declare(strict_types=1);
// 在 web 容器內執行：客戶按圖文選單「價目表」→ bot 用 reply 回價目表圖片＋說明（假 LINE，不會真的發）。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/line-price-list.php';

function expectPrice(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function priceHook(array $events): int {
    $body = json_encode(['destination' => 'Utest', 'events' => $events], JSON_THROW_ON_ERROR);
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Host: line-bot.example.test',
            'X-Line-Signature: ' . base64_encode(hash_hmac('sha256', $body, 'test-channel-secret', true))]]);
    curl_exec($curl);
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

function priceReplies(): array {
    if (!is_file('/tmp/line-reply-calls.log')) return [];
    return array_map(fn($l) => json_decode($l, true), file('/tmp/line-reply-calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
}

// 判斷句子
foreach (['價目表', ' 價目表 ', '價目表？', '請給我價目表', '菜單', '有菜單嗎?', '價格表', '最新的價目表', '供貨菜單'] as $t) {
    expectPrice(linePriceListRequest($t), "要價目表：「{$t}」");
}
foreach (['明天高麗菜兩箱', '高麗菜價目表上的5kg要兩箱', '查詢訂單', '服務店面', '訂購須知', '多少錢？', '嗨', '確認', ''] as $t) {
    expectPrice(!linePriceListRequest($t), "不是要價目表：「{$t}」");
}

// 圖檔：存在、JPEG、大小在 LINE 限制內（原圖 ≤ 10MB、預覽 ≤ 1MB）
$orig = '/srv/workbench/public/' . LINE_PRICE_LIST_IMAGE;
$prev = '/srv/workbench/public/' . LINE_PRICE_LIST_PREVIEW;
expectPrice(is_file($orig) && filesize($orig) <= 10 * 1024 * 1024 && getimagesize($orig)['mime'] === 'image/jpeg', '價目表原圖 JPEG ≤ 10MB');
expectPrice(is_file($prev) && filesize($prev) <= 1024 * 1024 && getimagesize($prev)['mime'] === 'image/jpeg', '價目表預覽 JPEG ≤ 1MB');
$static = curl_init(str_replace('line-webhook.php', LINE_PRICE_LIST_IMAGE, getenv('WEBHOOK_URL')));
curl_setopt_array($static, [CURLOPT_RETURNTRANSFER => true]);
$bytes = curl_exec($static);
expectPrice(curl_getinfo($static, CURLINFO_RESPONSE_CODE) === 200 && str_starts_with((string)curl_getinfo($static, CURLINFO_CONTENT_TYPE), 'image/jpeg')
    && strlen((string)$bytes) === filesize($orig), '網站直接提供價目表圖檔（200、image/jpeg）');

// webhook：圖文選單送「價目表」→ reply 圖片＋說明
$db = connectFarmDatabase();
@unlink('/tmp/line-reply-calls.log');
$now = (int)(microtime(true) * 1000);
$user = 'U' . str_repeat('9c3e', 8);
$event = fn(string $id, string $text, string $token, bool $redelivery = false) => ['type' => 'message', 'timestamp' => $now,
    'mode' => 'active', 'replyToken' => $token, 'webhookEventId' => 'evt-' . $id, 'deliveryContext' => ['isRedelivery' => $redelivery],
    'source' => ['type' => 'user', 'userId' => $user], 'message' => ['type' => 'text', 'id' => $id, 'text' => $text]];
expectPrice(priceHook([$event('price1', '價目表', 'tok-price-1')]) === 200, 'webhook 回 200');
$calls = priceReplies();
expectPrice(count($calls) === 1 && $calls[0]['token'] === 'tok-price-1', '回覆一次（用該則的 replyToken）');
$m = $calls[0]['messages'] ?? [];
expectPrice(count($m) === 2 && $m[0]['type'] === 'image'
    && $m[0]['originalContentUrl'] === 'https://line-bot.example.test/' . LINE_PRICE_LIST_IMAGE
    && $m[0]['previewImageUrl'] === 'https://line-bot.example.test/' . LINE_PRICE_LIST_PREVIEW, '第一則是新價目表圖片（https 網址、原圖＋預覽）');
expectPrice($m[1]['type'] === 'text' && $m[1]['text'] === LINE_PRICE_LIST_TEXT, '第二則是一行說明文字');
$inbox = $db->prepare("SELECT raw_text FROM line_inbox WHERE message_id = ?");
$inbox->execute(['price1']);
expectPrice($inbox->fetchColumn() === '價目表', '訊息照常收件（接單待辦由關鍵字過濾）');
$ack = $db->prepare("SELECT COUNT(*) FROM line_order_acknowledgements WHERE source_id = ?");
$ack->execute(['SRC-LINE-' . substr(hash('sha256', 'price1'), 0, 26)]);
expectPrice((int)$ack->fetchColumn() === 0, '不當成訂購訊息回覆');

// 重送不再回；一般訂單不回價目表；同一批有價目表＋訂單各回各的
expectPrice(priceHook([$event('price1', '價目表', 'tok-price-1b', true)]) === 200 && count(priceReplies()) === 1, 'LINE 重送同一則不重複回');
@unlink('/tmp/line-reply-calls.log');
priceHook([$event('price2', '菜單', 'tok-price-2'), $event('price3', '明天高麗菜5公斤裝兩箱', 'tok-price-3')]);
$calls = array_column(priceReplies(), null, 'token');
expectPrice(($calls['tok-price-2']['messages'][0]['type'] ?? null) === 'image', '「菜單」也回價目表圖片');
expectPrice(isset($calls['tok-price-3']) && ($calls['tok-price-3']['messages'][0]['type'] ?? null) === 'text'
    && !str_contains((string)$calls['tok-price-3']['text'], '價目表'), '訂購訊息照舊回辨識內容，不回價目表');
// 回覆失敗（replyToken 失效）只記 log，webhook 照常 200
expectPrice(priceHook([$event('price4', '價目表', 'reply-fail')]) === 200, '回覆失敗不影響收件');
$db->exec("DELETE FROM line_inbox WHERE message_id IN ('price1','price2','price3','price4')");
@unlink('/tmp/line-reply-calls.log');
