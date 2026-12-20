<?php
declare(strict_types=1);
/**
 * LINE 語音訂購的「辨識內容」回覆：文字訂單在 webhook 當下用 reply（免額度）回辨識內容，
 * 語音要等 worker 轉寫完（常超過 replyToken 有效時間），所以轉寫完成後改用 push（吃推播額度）回給「傳這則語音的人」。
 * - 只有聽得出商品＋數量的語音才回（和文字訂單同一套 isOrderText）；寒暄、聽不清楚的不回。
 * - 每則語音最多回一次（line_order_acknowledgements 去重；retry key 固定，網路重試也不會重複送）。
 * - 沒有 LINE 收件資料（電話錄音 CLI、示範單、舊資料）不推；超過 24 小時才轉寫完的也不推（客戶早就等不到了）。
 * 客戶回「確認」：lib/order-drafts.php orderDraftConfirm 也找得到這則語音，覆核卡顯示「客戶已確認」。
 */
require_once __DIR__ . '/order-notify.php';
require_once __DIR__ . '/order-drafts.php';

const VOICE_ACK_MAX_HOURS = 24;

/** 固定的 X-Line-Retry-Key（UUID 格式），同一個來源每次都一樣。 */
function lineRetryKeyFor(string $purpose, string $source): string {
    $h = hash('sha256', $purpose . ':' . $source);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
}

/** push 一則文字；成功（200，或 409 且 LINE 表示之前已接受）回 true。 */
function linePushText(string $to, string $text, string $retryKey): bool {
    $token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
    if (!$token) return false;
    $curl = curl_init(rtrim(getenv('OO_FARM_LINE_API') ?: 'https://api.line.me', '/') . '/v2/bot/message/push');
    $accepted = false;
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'X-Line-Retry-Key: ' . $retryKey],
        CURLOPT_POSTFIELDS => json_encode(['to' => $to, 'messages' => [['type' => 'text', 'text' => mb_substr($text, 0, 4900)]]], JSON_UNESCAPED_UNICODE),
        CURLOPT_HEADERFUNCTION => static function ($c, $header) use (&$accepted) {
            if (stripos($header, 'X-Line-Accepted-Request-Id:') === 0) $accepted = true;
            return strlen($header);
        }]);
    $result = curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return $result !== false && ($code === 200 || ($code === 409 && $accepted));
}

/** 語音逐字稿的辨識內容回覆文字（和文字訂單同一套格式），不是訂購內容回 null。 */
function voiceOrderAckText(PDO $db, ?string $sender, string $transcript, string $receivedAt): ?string {
    $products = $db->query('SELECT sku_id, name, specification, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
    $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
    $fields = extractVoiceOrder($transcript, new DateTimeImmutable(substr($receivedAt, 0, 10)), $customers, $products);
    // 訂購語音＝聽得出商品（或多規格品名）＋數量：語音規則（「菠菜，六公斤裝，兩箱」）或文字訂單同一套規則任一成立
    $heardOrder = (bool)array_filter($fields['lines'] ?? [], fn($l) => (!empty($l['sku_id']) || !empty($l['candidates'])) && ($l['quantity'] ?? 0) > 0);
    if (!$heardOrder && !isOrderText($db, $transcript)) return null;
    $draft = ['customer_id' => $fields['customer_id'], 'lines' => $fields['lines'], 'date' => $fields['delivery_date'],
        'delivery_address_text' => orderDraftAddress($transcript)];
    // 已綁定客戶的 LINE 帳號：客戶與預設送貨地址照綁定帶入（和文字訂單一樣）
    if ($sender !== null && lineCustomerTablesReady($db)) {
        $draft = lineCustomerApplyLink($draft + ['sender_code' => $sender],
            array_column(lineCustomerLinkState($db)['links'], 'customer_id', 'sender_code'));
    }
    $default = customerDefaultAddress($db, $draft['customer_id'] ?? null);
    $text = orderDraftReplyText($draft, array_column($products, null, 'sku_id'), array_column($customers, 'display_name', 'customer_id'),
        $default['address'] ?? null, orderDraftPrices($db));
    $heard = mb_strlen($transcript) > 120 ? mb_substr($transcript, 0, 120) . '…' : $transcript;
    return preg_replace_callback('/^已收到您的訂購訊息[^：\n]*：/u',
        fn() => "已收到您的語音訂購訊息。\n語音辨識：「{$heard}」\n目前辨識內容如下：", $text, 1);
}

/**
 * worker 轉寫完成（草稿已 commit）後呼叫。回傳 'sent'／'skipped'／'failed'。
 * 不在交易內呼叫（orderNotifyReady 可能要建表）。
 */
function voiceOrderAck(PDO $db, string $source): string {
    if (!preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $source)) return 'skipped';
    orderNotifyReady($db, true);
    $q = $db->prepare("SELECT sender_code, received_at, status FROM line_audio_jobs WHERE source_id = ?");
    $q->execute([$source]);
    $job = $q->fetch();
    if (!$job || $job['status'] !== 'done' || !$job['sender_code']) return 'skipped';
    $age = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->getTimestamp()
        - (new DateTimeImmutable($job['received_at'], new DateTimeZone('Asia/Taipei')))->getTimestamp();
    if ($age > VOICE_ACK_MAX_HOURS * 3600) return 'skipped';
    $q = $db->prepare('SELECT raw_text FROM phone_inbox WHERE source_id = ?');
    $q->execute([$source]);
    $transcript = $q->fetchColumn();
    if (!is_string($transcript) || trim($transcript) === '') return 'skipped';
    $q = $db->prepare('SELECT 1 FROM orders WHERE source_id = ?');
    $q->execute([$source]);
    if ($q->fetchColumn()) return 'skipped'; // 已建單：之後有訂單編號通知
    $text = voiceOrderAckText($db, $job['sender_code'], $transcript, (string)$job['received_at']);
    if ($text === null) return 'skipped';
    $to = orderTarget($db, $source);
    if (!$to) return 'skipped';
    $claim = $db->prepare('INSERT IGNORE INTO line_order_acknowledgements VALUES (?)');
    $claim->execute([$source]);
    if ($claim->rowCount() !== 1) return 'skipped';
    if (linePushText($to, $text, lineRetryKeyFor('voice-ack', $source))) return 'sent';
    error_log('LINE voice order ack push failed for ' . $source);
    return 'failed';
}
