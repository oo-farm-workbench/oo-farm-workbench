<?php
declare(strict_types=1);
// 在 web 容器內執行：送出已簽章的模擬 LINE webhook 事件，跑 worker，檢查草稿與佇列狀態。
// 需要環境變數：OO_FARM_LINE_CHANNEL_SECRET、OO_FARM_DB_*、OO_FARM_S3_*、WEBHOOK_URL、STUB_LOG。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/object-storage.php';

function expectAudio(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function postEvents(array $events, ?string $signature = null): int {
    $body = json_encode(['destination' => 'Uxxxxxxxx', 'events' => $events], JSON_THROW_ON_ERROR);
    $signature ??= base64_encode(hash_hmac('sha256', $body, getenv('OO_FARM_LINE_CHANNEL_SECRET'), true));
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Line-Signature: ' . $signature]]);
    $start = microtime(true);
    curl_exec($curl);
    $GLOBALS['lastWebhookMs'] = (microtime(true) - $start) * 1000;
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

function audioEvent(string $id, int $duration = 4200, bool $redelivery = false): array {
    return ['type' => 'message', 'mode' => 'active', 'timestamp' => 1796601600000, // 2026-12-07 08:00 Taipei
        'webhookEventId' => 'EV' . $id, 'deliveryContext' => ['isRedelivery' => $redelivery],
        'source' => ['type' => 'user', 'userId' => 'U0123456789abcdef0123456789abcdef'],
        'replyToken' => 'dummy', 'message' => ['id' => $id, 'type' => 'audio', 'duration' => $duration,
            'contentProvider' => ['type' => 'line']]];
}

function job(PDO $db, string $id): array|false {
    $q = $db->prepare('SELECT * FROM line_audio_jobs WHERE message_id = ?');
    $q->execute([$id]);
    return $q->fetch();
}

function runWorker(): string {
    return (string)shell_exec('php /tools/process-line-audio.php 2>&1');
}

function rewindRetry(PDO $db): void {
    $db->exec("UPDATE line_audio_jobs SET next_attempt_at = NOW() WHERE status = 'retry'");
}

$db = connectFarmDatabase();

expectAudio(postEvents([audioEvent('600000000001')], 'bad-signature') === 401, '簽章錯誤的事件被拒絕');
expectAudio(postEvents([audioEvent('600000000001')]) === 200, '語音事件回 200');
expectAudio($GLOBALS['lastWebhookMs'] < 1000, sprintf('webhook 不等轉寫就回應（%.0f ms）', $GLOBALS['lastWebhookMs']));
expectAudio(postEvents([audioEvent('600000000001', redelivery: true)]) === 200, 'LINE 重送同一事件回 200');
expectAudio((int)$db->query("SELECT COUNT(*) FROM line_audio_jobs")->fetchColumn() === 1, '重送不會重複排程');
$queued = job($db, '600000000001');
expectAudio($queued['status'] === 'queued' && strlen((string)$queued['sender_code']) === 12, '排入佇列並只保存雜湊後的聯絡代碼');

expectAudio(postEvents([audioEvent('expired'), audioEvent('preparing'), audioEvent('toolong', 600000),
    audioEvent('600000000002')]) === 200, '一次送多則語音');

echo runWorker();
$done = job($db, '600000000001');
expectAudio($done['status'] === 'done', '語音下載並轉寫完成');
$draft = $db->prepare('SELECT * FROM phone_inbox WHERE source_id = ?');
$draft->execute([$done['source_id']]);
$row = $draft->fetch();
expectAudio($row && $row['raw_text'] === '客戶代碼 C21，明天請送菠菜，六公斤裝，兩箱。', '逐字稿寫入 phone_inbox');
expectAudio($row['customer_id'] === 'C21' && $row['sku_id'] === 'SKU-017' && (float)$row['quantity'] === 2.0
    && $row['delivery_date'] === '2026-12-08' && $row['call_date'] === '2026-12-07', '擷取客戶、商品、數量、交期（明天=12/08）');
expectAudio($row['audio_key'] === 'voice/line/600000000001', '草稿記下原始語音的物件名稱');
$stored = objectGet('voice/line/600000000001', 8388608);
expectAudio($stored !== null && strlen($stored['bytes']) === 314560 && str_starts_with($stored['type'], 'audio/'),
    '原始語音存進 MinIO（大小、格式正確）');
expectAudio(objectGet('voice/line/600000000002', 8388608) !== null, '第二則語音也存進 MinIO');
expectAudio(objectGet('voice/line/expired', 8388608) === null, '下載失敗的語音不會留下物件');
expectAudio(objectGet('voice/line/not-there', 10) === null, '不存在的物件回 null（不受大小上限影響）');
expectAudio(job($db, 'expired')['status'] === 'failed', 'LINE 內容已過期（404）標為失敗');
expectAudio(job($db, 'toolong')['status'] === 'failed' && str_contains(job($db, 'toolong')['last_error'], '180'),
    '超過長度上限不下載，直接標失敗');
expectAudio(job($db, 'preparing')['status'] === 'retry', 'LINE 尚未準備好（202）排定重試');

// 轉寫完成後客戶收回語音：草稿刪除
expectAudio(postEvents([['type' => 'unsend', 'mode' => 'active', 'timestamp' => 1796601700000,
    'webhookEventId' => 'EVunsend', 'deliveryContext' => ['isRedelivery' => false],
    'source' => ['type' => 'user', 'userId' => 'U0123456789abcdef0123456789abcdef'],
    'unsend' => ['messageId' => '600000000002']]]) === 200, '收回事件回 200');
$two = job($db, '600000000002');
$draft->execute([$two['source_id']]);
expectAudio($two['status'] === 'unsent' && !$draft->fetch(), '收回的語音不留草稿');
expectAudio(objectGet('voice/line/600000000002', 8388608) === null, '收回的語音從 MinIO 刪除');

// 重試到上限後標失敗
for ($i = 0; $i < 5; $i++) { rewindRetry($db); runWorker(); }
$preparing = job($db, 'preparing');
expectAudio($preparing['status'] === 'failed' && (int)$preparing['attempts'] === 5, '重試 5 次後標為失敗');

// 工作台 API 看得到 LINE 語音草稿與失敗清單
$api = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
curl_setopt_array($api, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
$state = json_decode((string)curl_exec($api), true);
$voice = array_values(array_filter($state['phone_sources'] ?? [], fn($s) => ($s['via'] ?? null) === 'LINE'));
expectAudio(count($voice) === 1 && $voice[0]['source_id'] === $done['source_id'], '工作台 API 標示 LINE 語音草稿');
expectAudio(count(array_filter($state['line_audio_jobs'], fn($j) => $j['status'] === 'failed')) === 3,
    '工作台 API 列出無法轉寫的語音');
$audio = curl_init(str_replace('line-webhook.php', 'voice-audio.php?source_id=' . $done['source_id'], getenv('WEBHOOK_URL')));
curl_setopt_array($audio, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
$played = (string)curl_exec($audio);
expectAudio(curl_getinfo($audio, CURLINFO_RESPONSE_CODE) === 200 && strlen($played) === 314560
    && $played === $stored['bytes'], '工作台可以播放原始語音');
expectAudio(($voice[0]['has_audio'] ?? 0) == 1, '工作台 API 標示有原始語音');
$blocked = curl_init(str_replace('line-webhook.php', 'voice-audio.php?source_id=' . $done['source_id'], getenv('WEBHOOK_URL')));
curl_setopt_array($blocked, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: line-bot.example.com']]);
curl_exec($blocked);
expectAudio(curl_getinfo($blocked, CURLINFO_RESPONSE_CODE) === 403, '非工作台網址不能下載語音');
echo "--- stub calls\n" . file_get_contents(getenv('STUB_LOG'));
