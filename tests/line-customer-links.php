<?php
declare(strict_types=1);
// 在 web 容器內執行：LINE 帳號自動對應客戶（lib/line-customer.php）。
// 加好友 → 回覆店名／代碼綁定、模糊候選、失敗兩次轉人工、綁定後訂單自動帶客戶、
// 工作台預留自動記住、不覆蓋既有對應、改對應／解除綁定、舊資料庫自動建表。
// 回覆走假 LINE（tests/line-audio-stub-router.php 的 /v2/bot/message/reply，OO_FARM_LINE_API 指過去）。
require_once '/srv/workbench/public/workbench-bootstrap.php';

const REPLY_LOG = '/tmp/line-reply-calls.log';

function expectLink(bool $condition, string $label): void {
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

function baseEvent(string $user, string $type, ?string $token): array {
    return ['type' => $type, 'mode' => 'active', 'timestamp' => (int)(microtime(true) * 1000),
        'webhookEventId' => 'EV' . bin2hex(random_bytes(6)), 'deliveryContext' => ['isRedelivery' => false],
        'source' => ['type' => 'user', 'userId' => $user]] + ($token ? ['replyToken' => $token] : []);
}

function follow(string $user, string $token): array {
    return baseEvent($user, 'follow', $token) + ['follow' => ['isUnblocked' => false]];
}

function unfollow(string $user): array {
    return baseEvent($user, 'unfollow', null);
}

function say(string $user, string $id, string $text, string $token = ''): array {
    return baseEvent($user, 'message', $token ?: 'tok-' . $id) + ['message' => ['id' => $id, 'type' => 'text', 'text' => $text]];
}

function replies(string $token): array {
    $found = [];
    foreach (is_file(REPLY_LOG) ? file(REPLY_LOG, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $row = json_decode($line, true);
        if (($row['token'] ?? null) === $token) $found[] = $row['text'];
    }
    return $found;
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

function code(string $user): string {
    return substr(hash('sha256', $user), 0, 12);
}

function linkOf(PDO $db, string $user): array|false {
    $q = $db->prepare('SELECT * FROM line_customer_links WHERE sender_code = ?');
    $q->execute([code($user)]);
    return $q->fetch();
}

function pending(PDO $db, string $user): array|false {
    $q = $db->prepare('SELECT * FROM line_customer_pending WHERE sender_code = ?');
    $q->execute([code($user)]);
    return $q->fetch();
}

function inInbox(PDO $db, string $id): bool {
    $q = $db->prepare('SELECT 1 FROM line_inbox WHERE message_id = ?');
    $q->execute([$id]);
    return (bool)$q->fetchColumn();
}

function lineSource(array $state, string $messageId): ?array {
    $source = 'SRC-LINE-' . substr(hash('sha256', $messageId), 0, 26);
    foreach ($state['line_sources'] ?? [] as $row) if ($row['source_id'] === $source) return $row;
    return null;
}

function dropLinkTables(PDO $db): void {
    $db->exec('DROP TABLE IF EXISTS line_customer_links');
    $db->exec('DROP TABLE IF EXISTS line_customer_pending');
}

$db = connectFarmDatabase();
dropLinkTables($db);
@unlink(REPLY_LOG);

[$status, $state] = api();
expectLink($status === 200 && ($state['line_links'] ?? null) === [] && ($state['line_link_pending'] ?? null) === [],
    '還沒有對應表的舊資料庫：工作台照常讀取');

// 已是好友且沒有群發活動：主動發起對話，指令不當作店名或訂單。
$oldFriend = 'U9000000000000000000000000000c009';
$start = say($oldFriend, 'lc-start', '綁定');
expectLink(hook([$start]) === 200 && str_contains(replies('tok-lc-start')[0] ?? '', '請回覆您的店名或客戶代碼')
    && !inInbox($db, 'lc-start'), '沒有等待紀錄的舊好友傳「綁定」收到提示，不進待辦');
$start['deliveryContext']['isRedelivery'] = true;
hook([$start]);
expectLink(count(replies('tok-lc-start')) === 1 && (int)pending($db, $oldFriend)['attempts'] === 0,
    '重送指令只回一次且不計失敗');
hook([say($oldFriend, 'lc-short', '菠菜 2 箱')]);
expectLink(inInbox($db, 'lc-short') && (int)pending($db, $oldFriend)['attempts'] === 0,
    '等待綁定時短訂單照常收件');
hook([say($oldFriend, 'lc-ok', '確認'), say($oldFriend, 'lc-prices', '價目表'), say($oldFriend, 'lc-guide', '訂購須知')]);
expectLink(inInbox($db, 'lc-ok') && count(replies('tok-lc-prices')) === 1 && !replies('tok-lc-guide')
    && (int)pending($db, $oldFriend)['attempts'] === 0, '確認訂單、查價及選單都不占用綁定嘗試次數');
hook([say($oldFriend, 'lc-miss', '木棉')]);
hook([say($oldFriend, 'lc-again', ' 綁定客戶！ ')]);
expectLink(str_contains(replies('tok-lc-again')[0] ?? '', '請回覆您的店名或客戶代碼')
    && (int)pending($db, $oldFriend)['attempts'] === 1 && pending($db, $oldFriend)['last_text'] === '木棉',
    '重複傳綁定客戶只提示，保留既有錯誤次數與店名');
$db->prepare('UPDATE line_customer_pending SET started_at = NOW() - INTERVAL 25 HOUR WHERE sender_code = ?')
    ->execute([code($oldFriend)]);
hook([say($oldFriend, 'lc-restart', '綁定客戶'), say($oldFriend, 'lc-code', 'C04')]);
expectLink((linkOf($db, $oldFriend)['customer_id'] ?? null) === 'C04'
    && str_contains(replies('tok-lc-code')[0] ?? '', '已綁定：木棉食堂（C04）')
    && !inInbox($db, 'lc-code'), '過期後傳「綁定客戶」可重新開始，再回代碼綁定');
hook([say($oldFriend, 'lc-status', '綁定')]);
expectLink(str_contains(replies('tok-lc-status')[0] ?? '', '已綁定：木棉食堂（C04）')
    && !pending($db, $oldFriend) && !inInbox($db, 'lc-status'), '已綁定帳號只回目前狀態');
hook([say($oldFriend, 'lc-notcmd', '綁定客戶後明天要菠菜兩箱')]);
expectLink(inInbox($db, 'lc-notcmd'), '包含綁定字樣的訂單不被當成指令');
$byName = 'U8000000000000000000000000000c008';
hook([say($byName, 'lc-name-start', '綁定客戶'), say($byName, 'lc-name-reply', '木棉食堂')]);
expectLink((linkOf($db, $byName)['customer_id'] ?? null) === 'C04'
    && count(replies('tok-lc-name-start')) === 1 && count(replies('tok-lc-name-reply')) === 1,
    '無群發邀請也能傳「綁定客戶」後用完整店名綁定，兩步各回一次');
dropLinkTables($db);

// 加好友 → 回覆店名
$u1 = 'U1000000000000000000000000000c001';
expectLink(hook([follow($u1, 'tok-f1')]) === 200, '加好友事件回 200');
expectLink((bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
    AND table_name = 'line_customer_links'")->fetchColumn(), '舊資料庫收到加好友時自動建表');
expectLink((pending($db, $u1)['status'] ?? null) === 'waiting', '加好友後記為等待店名');
expectLink(str_contains(replies('tok-f1')[0] ?? '', '請回覆您的店名或客戶代碼'), '加好友回覆請客戶提供店名或代碼');
expectLink(hook([say($u1, 'lc-001', '木棉食堂', 'tok-t1')]) === 200, '回覆店名回 200');
$l1 = linkOf($db, $u1);
expectLink($l1 && $l1['customer_id'] === 'C04' && $l1['source'] === 'follow' && !pending($db, $u1), '完整店名綁定到唯一客戶（C04）');
expectLink((replies('tok-t1')[0] ?? '') === '已綁定：木棉食堂（C04）。之後直接傳訂單即可。', '回覆「已綁定：店名（代碼）」');
expectLink(!inInbox($db, 'lc-001'), '店名回覆不進接單待辦');
expectLink(hook([say($u1, 'lc-001', '木棉食堂', 'tok-t1')]) === 200 && !inInbox($db, 'lc-001')
    && count(replies('tok-t1')) === 1, 'LINE 重送店名回覆：不進待辦、不重複回覆');

// 綁定後的訂單自動帶客戶
hook([say($u1, 'lc-002', '明天高麗菜5公斤裝兩箱')]);
[, $state] = api();
$row = lineSource($state, 'lc-002');
expectLink($row && $row['customer_id'] === 'C04' && ($row['customer_from_link'] ?? false) === true,
    '綁定後的 LINE 訂單自動帶入客戶並標記 customer_from_link');
expectLink(!str_contains((string)$row['review_note'], '確認客戶代碼'), '已帶入客戶就不再提醒確認客戶');
expectLink(in_array(code($u1), array_column($state['line_links'], 'sender_code'), true), '工作台 API 列出已綁定的 LINE 帳號');

// 客戶代碼（全形、小寫）綁定
$u2 = 'U2000000000000000000000000000c002';
hook([follow($u2, 'tok-f2'), say($u2, 'lc-201', 'Ｃ０５', 'tok-t2')]);
expectLink((linkOf($db, $u2)['customer_id'] ?? null) === 'C05' && str_contains(replies('tok-t2')[0] ?? '', '（C05）'),
    '同一批事件：加好友後回覆全形客戶代碼也能綁定');

// 模糊 → 候選 → 回代碼
$u3 = 'U3000000000000000000000000000c003';
hook([follow($u3, 'tok-f3')]);
hook([say($u3, 'lc-301', '木棉', 'tok-t3')]);
$reply = replies('tok-t3')[0] ?? '';
expectLink(!linkOf($db, $u3) && str_contains($reply, '木棉食堂（C04）') && str_contains($reply, '請回覆客戶代碼'),
    '只回部分店名：列出候選請客戶回代碼');
expectLink(!inInbox($db, 'lc-301') && (int)pending($db, $u3)['attempts'] === 1, '候選回覆不進待辦，記一次失敗');
hook([say($u3, 'lc-302', 'c4', 'tok-t3b')]);
expectLink((linkOf($db, $u3)['customer_id'] ?? null) === 'C04' && !pending($db, $u3), '回覆候選代碼（c4）後綁定');

// 連續失敗兩次 → 轉人工，之後訊息照常進待辦
$u4 = 'U4000000000000000000000000000c004';
hook([follow($u4, 'tok-f4')]);
hook([say($u4, 'lc-401', '不存在的店', 'tok-t4')]);
expectLink(str_contains(replies('tok-t4')[0] ?? '', '請再確認'), '對不到店名：請客戶再確認');
hook([say($u4, 'lc-402', 'zzz', 'tok-t4b')]);
expectLink(str_contains(replies('tok-t4b')[0] ?? '', '已轉交人工確認') && pending($db, $u4)['status'] === 'manual'
    && !linkOf($db, $u4), '連續失敗兩次：回覆已轉交人工確認並結束等待');
hook([say($u4, 'lc-manual', '綁定客戶')]);
expectLink(str_contains(replies('tok-lc-manual')[0] ?? '', '人工確認') && pending($db, $u4)['status'] === 'manual'
    && !inInbox($db, 'lc-manual'), '人工確認中仍回覆狀態，不清除待處理資料');
hook([say($u4, 'lc-403', '菠菜 2 箱')]);
expectLink(inInbox($db, 'lc-403') && str_contains(replies('tok-lc-403')[0] ?? '', '目前辨識內容如下'), '轉人工後的訊息照常進接單待辦');
[, $state] = api();
$manual = array_values(array_filter($state['line_link_pending'], fn($p) => $p['sender_code'] === code($u4)));
expectLink($manual && $manual[0]['status'] === 'manual' && str_contains($manual[0]['last_text'], '不存在的店'),
    '工作台列出待人工確認的帳號與客戶回覆');
[$status, $state] = api(['action' => 'line_link', 'sender_code' => code($u4), 'customer_id' => 'C10']);
expectLink($status === 200 && (linkOf($db, $u4)['customer_id'] ?? null) === 'C10' && !pending($db, $u4),
    '工作台手動綁定待人工確認的帳號');

// 等待中傳來長訊息（看起來是訂單）不攔截；回覆失敗不影響 webhook
$u5 = 'U5000000000000000000000000000c005';
hook([follow($u5, 'tok-f5')]);
hook([say($u5, 'lc-501', '你好，請問明天可以送高麗菜五公斤裝兩箱、菠菜六公斤裝一箱到店裡嗎？謝謝')]);
expectLink(inInbox($db, 'lc-501') && pending($db, $u5)['status'] === 'waiting' && (int)pending($db, $u5)['attempts'] === 0,
    '等待店名時傳來的長訊息照常進待辦，繼續等待');
expectLink(hook([say($u5, 'lc-502', '橙光咖啡', 'reply-fail')]) === 200 && (linkOf($db, $u5)['customer_id'] ?? null) === 'C06',
    'LINE 回覆失敗時 webhook 仍回 200，綁定照常寫入');

// 已綁定的人重新加好友：直接歡迎
hook([unfollow($u1)]);
hook([follow($u1, 'tok-f1b')]);
expectLink(str_contains(replies('tok-f1b')[0] ?? '', '歡迎回來') && str_contains(replies('tok-f1b')[0], '（C04）')
    && !pending($db, $u1), '已綁定的人重新加好友：回歡迎訊息，不再詢問店名');

// LINE 語音：綁定客戶與逐字稿擷取的客戶不同時，以綁定為準並提示
$voiceSender = code('U0123456789abcdef0123456789abcdef');
[$status] = api(['action' => 'line_link', 'sender_code' => $voiceSender, 'customer_id' => 'C05']);
[, $state] = api();
$voice = array_values(array_filter($state['phone_sources'], fn($s) => ($s['sender_code'] ?? null) === $voiceSender));
expectLink($status === 200 && $voice && $voice[0]['customer_id'] === 'C05' && ($voice[0]['customer_from_link'] ?? false) === true
    && ($voice[0]['customer_link_conflict'] ?? null) === 'C21', 'LINE 語音草稿依綁定帶入客戶，並標出逐字稿提到的不同客戶');
api(['action' => 'line_unlink', 'sender_code' => $voiceSender]);

[$status] = api(['action' => 'line_link', 'sender_code' => 'nothex', 'customer_id' => 'C01']);
expectLink($status === 422, '聯絡代碼格式錯誤會被拒絕');
[$status] = api(['action' => 'line_link', 'sender_code' => 'abcdefabcdef', 'customer_id' => 'C01']);
expectLink($status === 422, '沒有訊息紀錄的 LINE 帳號不能綁定');
[$status] = api(['action' => 'line_link', 'sender_code' => code($u5), 'customer_id' => 'C99']);
expectLink($status === 422 && (linkOf($db, $u5)['customer_id'] ?? null) === 'C06', '不存在的客戶不能綁定');

// 工作台預留自動記住（舊資料庫：預留時自動建表）
dropLinkTables($db);
$u6 = 'U6000000000000000000000000000c006';
hook([say($u6, 'lc-601', '菠菜一箱'), say($u6, 'lc-602', '菠菜再一箱')]);
expectLink(inInbox($db, 'lc-601') && inInbox($db, 'lc-602'), '沒有對應表時文字訊息照常收件');
$product = $db->query("SELECT p.sku_id, p.kg_per_unit FROM products p JOIN inventory_availability a USING (sku_id)
    WHERE p.conversion_mode = 'fixed' AND p.source_unit = '箱' AND a.available_kg >= 3 * p.kg_per_unit
    ORDER BY a.available_kg DESC LIMIT 1")->fetch();
$received = $db->query("SELECT DATE(received_at) FROM line_inbox WHERE message_id = 'lc-601'")->fetchColumn();
$reserve = fn(string $id, string $customer) => api(['action' => 'reserve',
    'source' => 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26), 'customer_id' => $customer,
    'sku' => $product['sku_id'], 'quantity' => 1, 'date' => $received]);
[$status, $state] = $reserve('lc-601', 'C08');
$l6 = linkOf($db, $u6);
expectLink($status === 200 && $l6 && $l6['customer_id'] === 'C08' && $l6['source'] === 'workbench',
    '工作台預留 LINE 訂單時自動記住客戶（舊資料庫自動建表）');
[$status, $state] = $reserve('lc-602', 'C09');
expectLink($status === 200 && linkOf($db, $u6)['customer_id'] === 'C08', '已有對應時選不同客戶：預留成功但不覆蓋綁定');
$row = lineSource($state, 'lc-602');
expectLink($row && $row['customer_id'] === 'C09' && !isset($row['customer_from_link']), '已預留的單以訂單上的客戶為準');
[$status] = api(['action' => 'line_link', 'sender_code' => code($u6), 'customer_id' => 'C09']);
expectLink($status === 200 && linkOf($db, $u6)['customer_id'] === 'C09', '「更新這個 LINE 帳號的對應客戶」改綁定');
hook([say($u6, 'lc-603', '高麗菜一箱')]);
[, $state] = api();
expectLink((lineSource($state, 'lc-603')['customer_id'] ?? null) === 'C09', '改綁定後的新訂單帶入新客戶');
[$status, $state] = api(['action' => 'line_unlink', 'sender_code' => code($u6)]);
$row = lineSource($state, 'lc-603');
expectLink($status === 200 && !linkOf($db, $u6) && !isset($row['customer_from_link']), '解除綁定後不再自動帶客戶');
expectLink(lineSource($state, 'lc-601')['customer_id'] === 'C08', '解除綁定不影響已預留的訂單');
[$status] = api(['action' => 'line_unlink', 'sender_code' => code($u6)]);
expectLink($status === 422, '重複解除綁定會提示已解除');

foreach (['lc-601', 'lc-602'] as $id) {
    $source = 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26);
    api(['action' => 'cancel', 'source' => $source]);
}
echo "--- reply calls\n" . file_get_contents(REPLY_LOG);
