<?php
declare(strict_types=1);
// 在 web 容器內執行：webhook 收到 LINE 事件時抓好友名稱存進 line_profiles，工作台 state 帶出 line_names。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/line-customer.php';

function expectName(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function profileHook(array $events): int {
    $body = json_encode(['destination' => 'Utest', 'events' => $events], JSON_THROW_ON_ERROR);
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json',
            'X-Line-Signature: ' . base64_encode(hash_hmac('sha256', $body, 'test-channel-secret', true))]]);
    curl_exec($curl);
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

function profileState(): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
    return json_decode((string)curl_exec($curl), true);
}

$db = connectFarmDatabase();
$db->exec("DROP TABLE IF EXISTS line_profiles");
@unlink('/tmp/line-profile-calls.log');
$user = 'U' . str_repeat('ab12', 8);
$missing = 'U' . str_repeat('ffff', 8);
$sender = lineSenderCode($user);
$now = (int)(microtime(true) * 1000);
$text = fn(string $u, string $id) => ['type' => 'message', 'timestamp' => $now, 'mode' => 'active',
    'webhookEventId' => 'evt-' . $id, 'deliveryContext' => ['isRedelivery' => false],
    'source' => ['type' => 'user', 'userId' => $u], 'message' => ['type' => 'text', 'id' => $id, 'text' => '明天高麗菜兩箱']];
expectName(profileHook([$text($user, 'prof1')]) === 200, 'webhook 照常回 200');
$name = $db->prepare("SELECT display_name FROM line_profiles WHERE sender_code = ?");
$name->execute([$sender]);
expectName($name->fetchColumn() === '測試好友-ab12', '收到訊息時抓好友名稱（舊資料庫自動建表）');
$state = profileState();
expectName(($state['line_names'][$sender] ?? null) === '測試好友-ab12', '工作台 state 帶出 line_names');
expectName(profileHook([$text($user, 'prof2')]) === 200
    && count(file('/tmp/line-profile-calls.log')) === 1, '名稱還新就不重抓');
expectName(profileHook([$text($missing, 'prof3')]) === 200, '抓不到名稱時 webhook 仍回 200');
$name->execute([lineSenderCode($missing)]);
expectName($name->fetchColumn() === false, '抓不到名稱時不寫入');
$inbox = $db->prepare("SELECT COUNT(*) FROM line_inbox WHERE message_id IN ('prof1','prof2','prof3')");
$inbox->execute();
expectName((int)$inbox->fetchColumn() === 3, '訊息照常進待辦');
$db->exec("DELETE FROM line_inbox WHERE message_id IN ('prof1','prof2','prof3')");
