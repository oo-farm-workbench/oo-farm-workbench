<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/public/voice-order-fields.php';
require_once __DIR__ . '/line-customer.php';
require_once __DIR__ . '/order-numbers.php';

function orderNotifyReady(PDO $db, bool $create = false): bool {
    $ready = (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('line_delivery_targets','order_notifications','order_number_sequences',
            'customer_order_number_sequences','line_order_acknowledgements')")->fetchColumn() === 5;
    if ($ready && $create) orderNumbersReady($db, true);
    if ($ready || !$create) return $ready;
    orderNumbersReady($db, true);
    if ($db->inTransaction()) throw new LogicException('Notification schema cannot be created inside a transaction.');
    $db->exec('CREATE TABLE IF NOT EXISTS line_delivery_targets (
 sender_code VARCHAR(12) PRIMARY KEY, encrypted_user TEXT NOT NULL
) ENGINE=InnoDB');
    $db->exec("CREATE TABLE IF NOT EXISTS order_notifications (
 source_id VARCHAR(64) PRIMARY KEY, public_number VARCHAR(32) UNIQUE,
 retry_key CHAR(36) NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'pending',
 first_attempt DATETIME NULL, error_text VARCHAR(200) NULL, sent_at DATETIME NULL
) ENGINE=InnoDB");
    $db->exec('CREATE TABLE IF NOT EXISTS order_number_sequences (
 number_date CHAR(8) PRIMARY KEY, last_number INT NOT NULL
) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS customer_order_number_sequences (
 customer_id VARCHAR(24) NOT NULL, number_date CHAR(8) NOT NULL, last_number INT NOT NULL,
 PRIMARY KEY (customer_id, number_date)
) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS line_order_acknowledgements (
 source_id VARCHAR(64) PRIMARY KEY
) ENGINE=InnoDB');
    return true;
}
// Only encrypted delivery identifiers are stored; state API never selects this table.
// Keep the LINE channel secret stable, or re-collect targets on the next inbound message.
function orderTargetSave(PDO $db, string $sender, string $user): void {
    $secret = getenv('OO_FARM_LINE_CHANNEL_SECRET');
    if (!$secret || !preg_match('/^U[0-9a-f]{32}$/iD', $user)) return;
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($user, 'aes-256-gcm', hash('sha256', $secret, true), OPENSSL_RAW_DATA, $iv, $tag);
    $db->prepare('INSERT INTO line_delivery_targets VALUES (?, ?) ON DUPLICATE KEY UPDATE encrypted_user=VALUES(encrypted_user)')
        ->execute([$sender, base64_encode($iv . $tag . $cipher)]);
}
function orderTarget(PDO $db, string $source): ?string {
    $q = $db->prepare('SELECT sender_code FROM line_inbox WHERE source_id=? UNION ALL SELECT sender_code FROM line_audio_jobs WHERE source_id=?');
    $q->execute([$source, $source]);
    $sender = $q->fetchColumn();
    if (!$sender) return null;
    $q = $db->prepare('SELECT encrypted_user FROM line_delivery_targets WHERE sender_code=?');
    $q->execute([$sender]);
    $raw = base64_decode((string)$q->fetchColumn(), true);
    if (!$raw || strlen($raw) < 29) return null;
    return openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', getenv('OO_FARM_LINE_CHANNEL_SECRET') ?: '', true),
        OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) ?: null;
}
function orderSourceHasLineSender(PDO $db, string $source): bool {
    $q = $db->prepare('SELECT 1 FROM line_inbox WHERE source_id=? AND sender_code IS NOT NULL
        UNION ALL SELECT 1 FROM line_audio_jobs WHERE source_id=? AND sender_code IS NOT NULL');
    $q->execute([$source, $source]);
    return (bool)$q->fetchColumn();
}
function isOrderText(PDO $db, string $text): bool {
    $products = $db->query('SELECT * FROM products')->fetchAll();
    foreach (extractVoiceLines($text, $products) as $line) {
        // 有商品，或只有品名但主檔有多種規格（要問客戶規格）＋數量，都算訂購訊息
        if ((!empty($line['sku_id']) || !empty($line['candidates'])) && ($line['quantity'] ?? 0) > 0) return true;
    }
    return false;
}
function orderAckClaim(PDO $db, string $source, string $text): bool {
    if (!isOrderText($db, $text)) return false;
    $q = $db->prepare('INSERT IGNORE INTO line_order_acknowledgements VALUES (?)');
    $q->execute([$source]);
    return $q->rowCount() === 1;
}
// Must run within the inventory transaction: rollback also rolls back the number and outbox.
function orderNotifyQueue(PDO $db, string $source): void {
    // 沒有 LINE 帳號的來源（電話錄音 CLI 匯入、示範單）不排通知：只確保訂單編號，避免覆核卡出現「通知失敗」。
    // LINE 文字（line_inbox）與 LINE 語音（line_audio_jobs → phone_inbox，channel=PHONE）都有 sender_code，照常通知。
    if (!orderSourceHasLineSender($db, $source)) { orderNumberFor($db, 'ORD-' . $source); return; }
    $q=$db->prepare('SELECT 1 FROM order_notifications WHERE source_id=?');
    $q->execute([$source]);
    if ($q->fetchColumn()) {
        // 已有通知：只確認訂單編號一致（舊號會記進對照表，通知改用訂單編號）
        orderNumberFor($db, 'ORD-' . $source);
        return;
    }
    // 訂單編號存在 orders.order_no（lib/order-numbers.php：客戶代碼-接單日YYMMDD-流水號），通知沿用同一個號碼。
    $number = orderNumberFor($db, 'ORD-' . $source);
    if ($number !== null) {
        $hex=bin2hex(random_bytes(16));
        $uuid=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
        $db->prepare('INSERT INTO order_notifications (source_id, public_number, retry_key) VALUES (?, ?, ?)')->execute([$source,$number,$uuid]);
        return;
    }
    $day=(new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->format('Ymd');
    $q=$db->prepare('SELECT customer_id FROM orders WHERE source_id=?');
    $q->execute([$source]);
    $customer=$q->fetchColumn();
    if (!$customer) throw new RuntimeException('訂單缺少客戶代碼，無法產生編號。');
    $db->prepare('INSERT INTO customer_order_number_sequences VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE last_number=last_number+1')->execute([$customer,$day]);
    $q=$db->prepare('SELECT last_number FROM customer_order_number_sequences WHERE customer_id=? AND number_date=?');
    $q->execute([$customer,$day]);
    $number=$customer . '-' . substr($day,2) . '-' . str_pad((string)$q->fetchColumn(), 2, '0', STR_PAD_LEFT);
    $hex=bin2hex(random_bytes(16));
    $uuid=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
    $db->prepare('INSERT INTO order_notifications (source_id, public_number, retry_key) VALUES (?, ?, ?)')->execute([$source,$number,$uuid]);
}
function orderNotifySend(PDO $db, string $source): void {
    $lock='order-notify:' . substr(hash('sha256',$source),0,40);
    $q=$db->prepare('SELECT GET_LOCK(?, 0)'); $q->execute([$lock]);
    if (!$q->fetchColumn()) return;
    try {
        $q=$db->prepare("SELECT *, first_attempt < DATE_SUB(NOW(), INTERVAL 23 HOUR) AS retry_expired
            FROM order_notifications WHERE source_id=?");
        $q->execute([$source]); $n=$q->fetch();
        $q=$db->prepare('SELECT status FROM orders WHERE source_id=?'); $q->execute([$source]);
        if (!$n || $n['status']==='sent' || $q->fetchColumn()!=='reserved') return;
        // LINE retry keys expire after 24h: never risk duplicate delivery after that window.
        if ((int)$n['retry_expired'] === 1) throw new RuntimeException('重試期限已過，請人工核對 LINE 紀錄；勿重複建單。');
        $to=orderTarget($db,$source);
        if (!$to) throw new RuntimeException('沒有可用的 LINE 收件資料，無法通知；請客戶再傳訊息後重試。');
        $token=getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
        if (!$token) throw new RuntimeException('LINE 發送設定缺失，訂單仍已預留。');
        $db->prepare('UPDATE order_notifications SET first_attempt=COALESCE(first_attempt,NOW()) WHERE source_id=?')->execute([$source]);
        $curl=curl_init(rtrim(getenv('OO_FARM_LINE_API') ?: 'https://api.line.me','/') . '/v2/bot/message/push');
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$token,'X-Line-Retry-Key: '.$n['retry_key']],
            CURLOPT_POSTFIELDS=>json_encode(['to'=>$to,'messages'=>[['type'=>'text','text'=>'您的訂單已確認並預留，訂單編號：'.$n['public_number'].'。']]],JSON_UNESCAPED_UNICODE)]);
        $accepted=false;
        curl_setopt($curl,CURLOPT_HEADERFUNCTION,static function($curl,$header) use (&$accepted) { if (stripos($header,'X-Line-Accepted-Request-Id:')===0) $accepted=true; return strlen($header); });
        $result=curl_exec($curl); $code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if ($result===false || ($code!==200 && !($code===409 && $accepted))) throw new RuntimeException('LINE 通知未成功（HTTP '.$code.'），預留已完成，可重試通知。');
        $db->prepare("UPDATE order_notifications SET status='sent',sent_at=NOW(),error_text=NULL WHERE source_id=?")->execute([$source]);
    } catch (Throwable $e) {
        $message=$e instanceof RuntimeException ? $e->getMessage() : '通知暫時無法送出，預留已完成，可重試通知。';
        $db->prepare("UPDATE order_notifications SET status='failed',error_text=? WHERE source_id=?")->execute([$message,$source]);
    } finally { $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
}
function orderNotifyState(PDO $db): array {
    if (!orderNotifyReady($db)) return [];
    return $db->query('SELECT source_id, public_number, status, error_text, sent_at FROM order_notifications')->fetchAll(PDO::FETCH_UNIQUE);
}
