<?php
declare(strict_types=1);
// LINE 語音訂單（line_audio_jobs → phone_inbox，channel=PHONE）：
//  ① 轉寫完 push 辨識內容給傳語音的客戶（replyToken 已過期），每則一次、重送／重跑不重發；非訂購、超過 24 小時不推
//  ② 客戶回「確認」記到語音來源，覆核卡顯示客戶已確認
//  ③ 預留後跟文字訂單一樣 push「您的訂單已確認並預留，訂單編號：X。」，重複預留／重試不重發
//  ④ 沒有 LINE 帳號的電話來源（CLI 匯入）與示範單 DEMO-02 不排通知、不推
// 全部用假 LINE（tests/line-audio-stub-router.php），不連真的 LINE。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/voice-order-ack.php';
require_once '/tools/phone-audio-lib.php';
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') require_once '/srv/workbench/lib/accounting.php';

function checkVoice(bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); } echo "PASS $label\n"; }
function voicePost(array $events): int {
    $body = json_encode(['destination' => 'Uxxxxxxxx', 'events' => $events], JSON_THROW_ON_ERROR);
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json',
            'X-Line-Signature: ' . base64_encode(hash_hmac('sha256', $body, getenv('OO_FARM_LINE_CHANNEL_SECRET'), true))]]);
    curl_exec($curl);
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}
function voiceEvent(string $id, string $user, int $ms, bool $redelivery = false): array {
    return ['type' => 'message', 'mode' => 'active', 'timestamp' => $ms, 'webhookEventId' => 'EV' . $id,
        'deliveryContext' => ['isRedelivery' => $redelivery], 'source' => ['type' => 'user', 'userId' => $user],
        'replyToken' => 'voice-' . $id, 'message' => ['id' => $id, 'type' => 'audio', 'duration' => 4200, 'contentProvider' => ['type' => 'line']]];
}
function voiceText(string $id, string $user, string $text): array {
    return ['type' => 'message', 'mode' => 'active', 'timestamp' => (int)(microtime(true) * 1000), 'webhookEventId' => 'EV' . $id,
        'deliveryContext' => ['isRedelivery' => false], 'source' => ['type' => 'user', 'userId' => $user],
        'replyToken' => 'voice-' . $id, 'message' => ['id' => $id, 'type' => 'text', 'text' => $text]];
}
function voiceApi(?array $payload = null): array {
    global $db;
    if ($payload && getenv('OO_FARM_ACCOUNTING_ENABLED') === '1' && ($payload['action'] ?? '') === 'reserve') {
        $price = accountingPrices($db)[$payload['sku']];
        $payload['pricing'] = ['expected_revision' => 0, 'operator' => '語音通知測試', 'lines' => [
            ['sku_id' => $payload['sku'], 'basis' => $price['basis'], 'unit_price' => $price['unit_price'], 'default_price_id' => $price['price_id']]]];
    }
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787', 'Origin: http://127.0.0.1:8787', 'Content-Type: application/json']]);
    if ($payload) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload)]);
    $body = curl_exec($curl);
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode((string)$body, true), (string)$body];
}
function pushesTo(string $user): array {
    if (!is_file('/tmp/order-push.log')) return [];
    $out = [];
    foreach (file('/tmp/order-push.log') as $line) {
        $row = json_decode($line, true);
        if (($row['body']['to'] ?? null) === $user) $out[] = $row;
    }
    return $out;
}
function worker(): string { return (string)shell_exec('php /tools/process-line-audio.php 2>&1'); }

$db = connectFarmDatabase();
@unlink('/tmp/whisper-text');
@unlink('/tmp/order-push-mode');
$user = 'U' . str_repeat('7', 32);
$now = (int)(microtime(true) * 1000);
$source = 'SRC-PHONE-' . substr(hash('sha256', 'line-audio:voicenotify1'), 0, 24);

// ① 轉寫完推辨識內容
checkVoice(voicePost([voiceEvent('voicenotify1', $user, $now)]) === 200, '語音事件收件');
checkVoice(pushesTo($user) === [], '轉寫前不推');
$log = worker();
$q = $db->prepare('SELECT status FROM line_audio_jobs WHERE source_id = ?'); $q->execute([$source]);
checkVoice($q->fetchColumn() === 'done', '語音轉寫完成');
$acks = pushesTo($user);
if (count($acks) !== 1) fwrite(STDERR, $log);
checkVoice(count($acks) === 1, '轉寫完 push 一則辨識內容');
$ackText = $acks[0]['body']['messages'][0]['text'] ?? '';
checkVoice(str_contains($ackText, '已收到您的語音訂購訊息') && str_contains($ackText, '菠菜') && str_contains($ackText, '回覆「確認」')
    && str_contains($ackText, '語音辨識：「客戶代碼 C21'), '辨識內容含逐字稿、品項、確認說明');
checkVoice(str_contains($ackText, 'C21') && str_contains($ackText, "」\n目前辨識內容如下：\n店名／客戶："), '辨識內容帶出客戶、格式完整');
checkVoice((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/', $acks[0]['key']), '辨識內容 push 帶 retry key');
$reply = is_file('/tmp/line-reply-calls.log') ? file_get_contents('/tmp/line-reply-calls.log') : '';
checkVoice(!str_contains($reply, 'voice-voicenotify1'), '語音不用（已過期的）replyToken');
voicePost([voiceEvent('voicenotify1', $user, $now, true)]);
worker();
checkVoice(voiceOrderAck($db, $source) === 'skipped' && count(pushesTo($user)) === 1, 'LINE 重送／worker 重跑／再呼叫都不重推');

// 非訂購語音、超過 24 小時才轉寫完的語音：不推
file_put_contents('/tmp/whisper-text', '你好，請問明天有營業嗎？');
voicePost([voiceEvent('voicenotify2', $user, $now)]);
worker();
checkVoice(count(pushesTo($user)) === 1, '非訂購語音不推');
@unlink('/tmp/whisper-text');
voicePost([voiceEvent('voicenotify3', $user, $now - 25 * 3600 * 1000)]);
worker();
checkVoice(count(pushesTo($user)) === 1, '超過 24 小時的語音不推辨識內容');

// ② 客戶回「確認」
@unlink('/tmp/line-reply-calls.log');
voicePost([voiceText('voicenotify-ok', $user, '確認')]);
$reply = is_file('/tmp/line-reply-calls.log') ? file_get_contents('/tmp/line-reply-calls.log') : '';
checkVoice(str_contains($reply, '已收到您的確認'), '回「確認」有回覆');
$q = $db->prepare('SELECT COUNT(*) FROM line_order_confirmations WHERE source_id = ?'); $q->execute([$source]);
checkVoice((int)$q->fetchColumn() === 1, '確認記在語音來源');
[, $state] = voiceApi();
$card = array_values(array_filter($state['phone_sources'] ?? [], fn($s) => $s['source_id'] === $source))[0] ?? null;
checkVoice($card !== null && !empty($card['customer_confirmed_at']) && ($card['via'] ?? null) === 'LINE', '覆核卡（LINE 語音）顯示客戶已確認');

// ③ 預留後推訂單編號（和文字訂單同格式、同去重）
$payload = ['action' => 'reserve', 'source' => $source, 'customer_id' => 'C21', 'sku' => 'SKU-017', 'quantity' => 1,
    'date' => (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Taipei')))->format('Y-m-d')];
[$code, , $raw] = voiceApi($payload);
checkVoice($code === 200, '語音單預留成功');
$n = orderNotifyState($db)[$source] ?? null;
$q = $db->prepare('SELECT order_no, channel FROM orders WHERE source_id = ?'); $q->execute([$source]); $order = $q->fetch();
checkVoice($order['channel'] === 'PHONE' && $n && $n['status'] === 'sent' && $n['public_number'] === $order['order_no'], '語音單（channel=PHONE）通知已送、編號＝訂單編號');
$pushes = pushesTo($user);
checkVoice(count($pushes) === 2 && $pushes[1]['body']['messages'][0]['text'] === '您的訂單已確認並預留，訂單編號：' . $order['order_no'] . '。', '推給同一位客戶、格式和文字訂單相同');
checkVoice(!str_contains($raw, $user) && !str_contains($raw, 'encrypted_user'), 'state 不曝露 LINE userId');
voiceApi($payload);
voiceApi(['action' => 'retry-order-notification', 'source' => $source]);
checkVoice(count(pushesTo($user)) === 2, '重複預留／重試不重推');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$source]);

// ④ 沒有 LINE 帳號的電話來源：預留照常、有訂單編號，但不排通知、不推
$plain = 'SRC-PHONE-' . substr(hash('sha256', 'voicenotify-plain-phone'), 0, 24);
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Taipei'));
savePhoneDraft($db, $plain, '客戶代碼 C21，明天請送菠菜，六公斤裝，一箱。', $today, $today->format('Y-m-d 09:00:00'));
$before = is_file('/tmp/order-push.log') ? count(file('/tmp/order-push.log')) : 0;
$payload['source'] = $plain;
[$code] = voiceApi($payload);
$q = $db->prepare('SELECT order_no FROM orders WHERE source_id = ?'); $q->execute([$plain]);
checkVoice($code === 200 && preg_match('/^C21-\d{6}-\d{2}$/', (string)$q->fetchColumn()), '無 LINE 電話單照常預留並有編號');
checkVoice(!isset(orderNotifyState($db)[$plain]), '無 LINE 電話單不排通知（不會顯示通知失敗）');
checkVoice((is_file('/tmp/order-push.log') ? count(file('/tmp/order-push.log')) : 0) === $before, '無 LINE 電話單不推');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$plain]);
checkVoice((int)$db->query("SELECT COUNT(*) FROM order_notifications WHERE source_id LIKE 'SRC-DEMO-%'")->fetchColumn() === 0, '示範單（含 DEMO-02）不排通知');
