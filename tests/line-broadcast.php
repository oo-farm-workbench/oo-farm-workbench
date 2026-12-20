<?php
declare(strict_types=1);
// 在 web 容器內執行：群發邀請既有好友綁定客戶（lib/line-broadcast.php、api.php action=line_broadcast_invite）。
// 群發成功寫紀錄、假 LINE 收到 broadcast 與 X-Line-Retry-Key、10 分鐘擋重複、沒 token、LINE 錯誤翻成中文、
// 7 天內精準店名／代碼綁定（不進待辦）、一般訂單與部分店名照常進待辦、超過 7 天不綁、已綁定不改綁、
// 舊版對應表 ENUM 自動升級、連線逾時後重試沿用同一個 retry key。
// LINE 走假服務（tests/line-audio-stub-router.php，OO_FARM_LINE_API 指過去）。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/line-customer.php';

const REPLY_LOG = '/tmp/line-reply-calls.log';
const BROADCAST_LOG = '/tmp/line-broadcast-calls.log';
const BROADCAST_MODE = '/tmp/line-broadcast-mode';

function expectCast(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function hook(array $events): int {
    $body = json_encode(['destination' => 'Uxxxxxxxx', 'events' => $events], JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, getenv('OO_FARM_LINE_CHANNEL_SECRET'), true));
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Line-Signature: ' . $signature]]);
    curl_exec($curl);
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

function event(string $user, string $type, ?string $token): array {
    return ['type' => $type, 'mode' => 'active', 'timestamp' => (int)(microtime(true) * 1000),
        'webhookEventId' => 'EV' . bin2hex(random_bytes(6)), 'deliveryContext' => ['isRedelivery' => false],
        'source' => ['type' => 'user', 'userId' => $user]] + ($token ? ['replyToken' => $token] : []);
}

function say(string $user, string $id, string $text): array {
    return event($user, 'message', 'tok-' . $id) + ['message' => ['id' => $id, 'type' => 'text', 'text' => $text]];
}

function replies(string $token): array {
    $found = [];
    foreach (is_file(REPLY_LOG) ? file(REPLY_LOG, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $row = json_decode($line, true);
        if (($row['token'] ?? null) === $token) $found[] = $row['text'];
    }
    return $found;
}

function casts(): array {
    return array_map(fn($l) => json_decode($l, true), is_file(BROADCAST_LOG) ? file(BROADCAST_LOG, FILE_IGNORE_NEW_LINES) : []);
}

function api(?array $payload = null): array {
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

function cast(string $message, string $mode = ''): array {
    file_put_contents(BROADCAST_MODE, $mode);
    return api(['action' => 'line_broadcast_invite', 'message' => $message]);
}

function code(string $user): string {
    return substr(hash('sha256', $user), 0, 12);
}

function linkOf(PDO $db, string $user): array|false {
    $q = $db->prepare('SELECT * FROM line_customer_links WHERE sender_code = ?');
    $q->execute([code($user)]);
    return $q->fetch();
}

function inInbox(PDO $db, string $id): bool {
    $q = $db->prepare('SELECT 1 FROM line_inbox WHERE message_id = ?');
    $q->execute([$id]);
    return (bool)$q->fetchColumn();
}

function lastCast(PDO $db): array {
    return $db->query('SELECT * FROM line_broadcasts ORDER BY id DESC LIMIT 1')->fetch();
}

function ageCasts(PDO $db, string $interval): void {
    $db->exec("UPDATE line_broadcasts SET sent_at = NOW() - INTERVAL $interval");
}

$db = connectFarmDatabase();
$db->exec('DROP TABLE IF EXISTS line_broadcasts');
@unlink(REPLY_LOG);
@unlink(BROADCAST_LOG);
@unlink(BROADCAST_MODE);
// 模擬 008 舊版對應表（source 只有 follow／workbench）
lineCustomerTablesReady($db, true);
$db->exec("DELETE FROM line_customer_links WHERE source = 'broadcast'");
$db->exec("ALTER TABLE line_customer_links MODIFY source ENUM('follow','workbench') NOT NULL");
$tableExists = fn() => (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
    AND table_name = 'line_broadcasts'")->fetchColumn();
$message = LINE_BROADCAST_DEFAULT_MESSAGE;

[$status, $state] = api();
$info = $state['line_broadcast'] ?? [];
expectCast($status === 200 && ($info['ready'] ?? null) === true && array_key_exists('last', $info) && $info['last'] === null
    && str_contains($info['default_message'] ?? '', '請回覆您的店名或客戶代碼'), '工作台讀到群發設定（尚未群發、預設訊息）');

// 還沒群發：沒加好友流程的人回店名照常進待辦
$u0 = 'UB000000000000000000000000000b000';
hook([say($u0, 'bc-001', '木棉食堂')]);
expectCast(inInbox($db, 'bc-001') && !linkOf($db, $u0) && replies('tok-bc-001') === [], '沒有群發時：回店名照常進待辦、不綁定');

// 沒有 token：清楚錯誤，不呼叫 LINE、不建表
$token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
putenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
try {
    lineBroadcastSend($db, $message);
    $error = '';
} catch (DomainException $e) {
    $error = $e->getMessage();
}
putenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN=' . $token);
expectCast(str_contains($error, '尚未設定 LINE Channel access token') && casts() === [] && !$tableExists(),
    '沒有設定 token：回清楚錯誤、不呼叫 LINE');

// LINE 錯誤翻成中文；失敗有紀錄但不擋下一次
[$status, $body] = cast($message, 'quota');
$row = lastCast($db);
expectCast($status === 422 && str_contains($body['error'] ?? '', '本月的 LINE 訊息額度已用完') && $row['status'] === 'failed'
    && (int)$row['http_status'] === 429 && str_contains((string)$row['error'], '額度'), '額度用完（429）翻成中文並記錄失敗（自動建表）');
$type = $db->query("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'line_customer_links' AND column_name = 'source'")->fetchColumn();
expectCast(str_contains((string)$type, "'broadcast'"), '舊版對應表 source ENUM 自動升級加上 broadcast');
[$status, $body] = cast($message, 'forbidden');
expectCast($status === 422 && str_contains($body['error'] ?? '', '沒有群發權限'), '403 翻成「沒有群發權限」');
[$status, $body] = cast($message, 'server');
expectCast($status === 422 && str_contains($body['error'] ?? '', 'LINE 伺服器暫時故障'), '5xx 翻成「LINE 伺服器暫時故障」');
expectCast(str_contains(lineBroadcastError(429, 'Too Many Requests'), '限制發送頻率')
    && str_contains(lineBroadcastError(401, ''), 'token 無效'), '429 頻率限制、401 token 無效的翻譯');
[, $state] = api();
expectCast(($state['line_broadcast']['last']['status'] ?? null) === 'failed'
    && str_contains($state['line_broadcast']['last']['error'] ?? '', 'LINE 伺服器暫時故障'), '工作台顯示上次群發失敗與原因');

// 成功群發
$before = count(casts());
[$status, $state] = cast($message);
$row = lastCast($db);
$sent = casts()[$before] ?? [];
expectCast($status === 200 && $row['status'] === 'sent' && $row['message'] === $message && $row['finished_at'] !== null
    && str_starts_with((string)$row['request_id'], 'req-') && $row['error'] === null, '群發成功：寫入紀錄（狀態、request id）');
expectCast(count(casts()) === $before + 1 && ($sent['text'] ?? null) === $message && ($sent['type'] ?? null) === 'text'
    && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', (string)($sent['retry_key'] ?? ''))
    && $sent['retry_key'] === $row['retry_key'], '假 LINE 收到 broadcast 文字與 UUID 格式的 X-Line-Retry-Key');
expectCast(count(array_unique(array_column(casts(), 'retry_key'))) === count(casts()), '每次群發用不同的 retry key');
$last = $state['line_broadcast']['last'] ?? [];
expectCast(($last['status'] ?? null) === 'sent' && ($last['bind_open'] ?? null) === true && !empty($last['bind_until']),
    '工作台顯示上次群發時間、已送出與自動綁定期限');

// 10 分鐘內重複按
[$status, $body] = cast('另一則訊息');
expectCast($status === 422 && str_contains($body['error'] ?? '', '10 分鐘內不能重複發送') && count(casts()) === $before + 1
    && (int)$db->query('SELECT COUNT(*) FROM line_broadcasts')->fetchColumn() === 4, '10 分鐘內重複群發被擋下，不呼叫 LINE');
[$status] = cast('   ');
expectCast($status === 422, '空白訊息不能群發');

// 7 天內：精準店名（含客套、標點）綁定，不進待辦
$u1 = 'UB100000000000000000000000000b001';
expectCast(hook([say($u1, 'bc-101', '您好，我是 木棉食堂！')]) === 200, '群發後回覆的 webhook 回 200');
$l1 = linkOf($db, $u1);
expectCast($l1 && $l1['customer_id'] === 'C04' && $l1['source'] === 'broadcast' && $l1['bind_message_id'] === 'bc-101',
    '「您好，我是 木棉食堂！」精準對到 C04，以 broadcast 綁定');
expectCast((replies('tok-bc-101')[0] ?? '') === '已綁定：木棉食堂（C04）。之後直接傳訂單即可。' && !inInbox($db, 'bc-101'),
    '回覆「已綁定：木棉食堂（C04）」，這則不進接單待辦');
hook([say($u1, 'bc-101', '您好，我是 木棉食堂！')]);
expectCast(!inInbox($db, 'bc-101') && count(replies('tok-bc-101')) === 1, 'LINE 重送綁定訊息：不進待辦、不重複回覆');
hook([say($u1, 'bc-102', '明天菠菜一箱')]);
[, $state] = api();
$source = 'SRC-LINE-' . substr(hash('sha256', 'bc-102'), 0, 26);
$row = array_values(array_filter($state['line_sources'], fn($s) => $s['source_id'] === $source))[0] ?? [];
expectCast(inInbox($db, 'bc-102') && ($row['customer_id'] ?? null) === 'C04' && ($row['customer_from_link'] ?? false) === true
    && in_array('broadcast', array_column($state['line_links'], 'source'), true), '綁定後的訂單自動帶入客戶；工作台列出 broadcast 綁定');

// 客戶代碼
$u2 = 'UB200000000000000000000000000b002';
hook([say($u2, 'bc-201', 'c 6 謝謝')]);
expectCast((linkOf($db, $u2)['customer_id'] ?? null) === 'C06' && !inInbox($db, 'bc-201')
    && str_contains(replies('tok-bc-201')[0] ?? '', '（C06）'), '回覆客戶代碼「c 6 謝謝」綁定 C06');

// 一般訂單、部分店名：照常進待辦，不回覆、不計失敗
$u3 = 'UB300000000000000000000000000b003';
hook([say($u3, 'bc-301', '明天高麗菜兩箱')]);
hook([say($u3, 'bc-302', '木棉')]);
$pending = $db->prepare('SELECT 1 FROM line_customer_pending WHERE sender_code = ?');
$pending->execute([code($u3)]);
expectCast(inInbox($db, 'bc-301') && inInbox($db, 'bc-302') && !linkOf($db, $u3) && !$pending->fetchColumn()
    && count(replies('tok-bc-301')) <= 1 && !str_contains(replies('tok-bc-301')[0] ?? '', '綁定')
    && (replies('tok-bc-301') === [] || str_contains(replies('tok-bc-301')[0], '請問以下品項要哪一種規格'))
    && replies('tok-bc-302') === [], '一般訂單與部分店名照常進待辦，不回綁定訊息、不記失敗（高麗菜有兩種規格只回詢問規格）');

// 已綁定的人回店名：照常進待辦，不改綁
$u4 = 'UB400000000000000000000000000b004';
hook([say($u4, 'bc-401', '高麗菜一箱')]);
[$status] = api(['action' => 'line_link', 'sender_code' => code($u4), 'customer_id' => 'C10']);
hook([say($u4, 'bc-402', '木棉食堂')]);
$l4 = linkOf($db, $u4);
expectCast($status === 200 && $l4['customer_id'] === 'C10' && $l4['source'] === 'workbench' && inInbox($db, 'bc-402')
    && replies('tok-bc-402') === [], '已綁定的人回別的店名：照常進待辦，不改綁、不回覆');

// 待人工確認的人：不走群發綁定
$u5 = 'UB500000000000000000000000000b005';
hook([event($u5, 'follow', 'tok-bf5') + ['follow' => ['isUnblocked' => false]]]);
hook([say($u5, 'bc-501', '不存在的店')]);
hook([say($u5, 'bc-502', 'zzz')]);
hook([say($u5, 'bc-503', '木棉食堂')]);
expectCast(!linkOf($db, $u5) && inInbox($db, 'bc-503') && replies('tok-bc-503') === [], '待人工確認的帳號回店名：照常進待辦，不綁定');

// 超過 7 天：不再綁定
ageCasts($db, '8 DAY');
$u6 = 'UB600000000000000000000000000b006';
hook([say($u6, 'bc-601', '木棉食堂')]);
[, $state] = api();
expectCast(!linkOf($db, $u6) && inInbox($db, 'bc-601') && replies('tok-bc-601') === []
    && ($state['line_broadcast']['last']['bind_open'] ?? null) === false, '群發超過 7 天：回店名照常進待辦，不綁定');

// 連線逾時（不確定有沒有送出）：同內容重試沿用同一個 retry key；LINE 回 409（已接受）視為已送出
$api = getenv('OO_FARM_LINE_API');
putenv('OO_FARM_LINE_API=http://127.0.0.1:9');
try {
    lineBroadcastSend($db, '逾時測試');
    $error = '';
} catch (DomainException $e) {
    $error = $e->getMessage();
}
putenv('OO_FARM_LINE_API=' . $api);
$timeout = lastCast($db);
expectCast(str_contains($error, '連不上 LINE 伺服器') && $timeout['status'] === 'failed' && $timeout['http_status'] === null,
    '連不上 LINE：記錄失敗並提示可安全重試');
file_put_contents(BROADCAST_MODE, 'accepted');
lineBroadcastSend($db, '逾時測試');
$retry = lastCast($db);
$all = casts();
expectCast($retry['status'] === 'sent' && $retry['retry_key'] === $timeout['retry_key'] && $retry['request_id'] === 'req-accepted'
    && (end($all)['retry_key'] ?? null) === $timeout['retry_key'], '重試沿用同一個 retry key；409 已接受視為已送出');

@unlink(BROADCAST_MODE);
echo "--- broadcast calls\n" . file_get_contents(BROADCAST_LOG);
