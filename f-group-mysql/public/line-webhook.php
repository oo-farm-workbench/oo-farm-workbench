<?php
declare(strict_types=1);
require_once __DIR__ . '/workbench-bootstrap.php';
require_once dirname(__DIR__) . '/lib/order-notify.php';
require_once dirname(__DIR__) . '/lib/order-drafts.php';
require_once dirname(__DIR__) . '/lib/line-price-list.php';

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$secret = getenv('OO_FARM_LINE_CHANNEL_SECRET');
if (!$secret) {
    http_response_code(503);
    exit;
}
$raw = file_get_contents('php://input', false, null, 0, 1048577);
if ($raw === false || strlen($raw) > 1048576) {
    http_response_code(413);
    exit;
}
$signature = base64_encode(hash_hmac('sha256', $raw, $secret, true));
if (!hash_equals($signature, $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '')) {
    http_response_code(401);
    exit;
}

try {
    $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($payload['events'] ?? null) || !array_is_list($payload['events'])) {
        throw new JsonException('Expected LINE events');
    }
} catch (JsonException $e) {
    http_response_code(400);
    exit;
}

$messages = [];
$audioJobs = [];
$fileJobs = [];
$unsentIds = [];
// 加好友綁定客戶（lib/line-customer.php）：follow／unfollow 與文字訊息依序交給綁定流程。
$linkEvents = [];
// LINE 好友名稱：sender_code => userId（只在記憶體，用來抓顯示名稱，不存 userId）
$profileUsers = [];
$orderReplyTokens = [];
// 要價目表的訊息（圖文選單「價目表」）：回價目表圖片（lib/line-price-list.php）。訊息照常收件（接單待辦會自動過濾）。
$priceListReplies = [];
$taipei = new DateTimeZone('Asia/Taipei');
foreach ($payload['events'] as $event) {
    if (($event['source']['type'] ?? null) !== 'user') continue;
    $timestamp = $event['timestamp'] ?? null;
    if (!is_int($timestamp) || $timestamp < 0 || $timestamp > 253402214399000) continue;
    $receivedAt = (new DateTimeImmutable('@' . intdiv($timestamp, 1000)))
        ->setTimezone($taipei)->format('Y-m-d H:i:s');
    $type = $event['type'] ?? '';
    $eventUser = $event['source']['userId'] ?? null;
    if (is_string($eventUser) && $type !== 'unfollow') $profileUsers[substr(hash('sha256', $eventUser), 0, 12)] = $eventUser;
    if ($type === 'message' && ($event['message']['type'] ?? null) === 'text') {
        $id = $event['message']['id'] ?? null;
        $text = $event['message']['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || strlen($text) > 65535) continue;
        $userId = $event['source']['userId'] ?? null;
        $sender = is_string($userId) ? substr(hash('sha256', $userId), 0, 12) : null;
        $unsentAt = null;
    } elseif ($type === 'message' && ($event['message']['type'] ?? null) === 'audio') {
        // 語音訊息：只排入佇列，下載與轉寫交給 cli/process-line-audio.php，webhook 才能立刻回 200。
        $id = $event['message']['id'] ?? null;
        if (($event['message']['contentProvider']['type'] ?? 'line') !== 'line') continue;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) continue;
        $duration = $event['message']['duration'] ?? null;
        $userId = $event['source']['userId'] ?? null;
        $audioJobs[] = [$id, 'SRC-PHONE-' . substr(hash('sha256', 'line-audio:' . $id), 0, 24),
            is_string($userId) ? substr(hash('sha256', $userId), 0, 12) : null,
            is_int($duration) && $duration >= 0 ? $duration : null, $receivedAt];
        continue;
    } elseif ($type === 'message' && in_array($event['message']['type'] ?? null, ['image', 'file'], true)) {
        // 圖片／檔案（傳真原件）：只排入佇列，下載與保存交給 worker（cli/line-file-lib.php）。
        // 只收 PDF、JPG、PNG，8 MB 以內；其他檔案略過。實際格式由 worker 下載後再檢查一次。
        $id = $event['message']['id'] ?? null;
        $kind = $event['message']['type'];
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) continue;
        $fileName = null;
        if ($kind === 'image') {
            if (($event['message']['contentProvider']['type'] ?? 'line') !== 'line') continue;
        } else {
            $fileName = $event['message']['fileName'] ?? null;
            $fileSize = $event['message']['fileSize'] ?? null;
            if (!is_string($fileName) || !preg_match('/\.(pdf|jpe?g|png)$/iD', $fileName)) continue;
            if (is_int($fileSize) && $fileSize > 8388608) continue;
            $fileName = mb_substr($fileName, 0, 255, 'UTF-8');
        }
        $userId = $event['source']['userId'] ?? null;
        $fileJobs[] = [$id, $kind, $fileName, is_string($userId) ? substr(hash('sha256', $userId), 0, 12) : null, $receivedAt];
        continue;
    } elseif ($type === 'unsend') {
        $id = $event['unsend']['messageId'] ?? null;
        $text = $sender = null;
        $unsentAt = $receivedAt;
        if (is_string($id)) $unsentIds[] = $id;
    } elseif ($type === 'follow' || $type === 'unfollow') {
        // 加好友：回覆請客戶提供店名或客戶代碼；封鎖：結束等待。
        $userId = $event['source']['userId'] ?? null;
        if (is_string($userId)) $linkEvents[] = ['type' => $type, 'sender' => substr(hash('sha256', $userId), 0, 12),
            'reply_token' => is_string($event['replyToken'] ?? null) ? $event['replyToken'] : null,
            'message_id' => null, 'text' => null];
        continue;
    } else {
        continue;
    }
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) continue;
    if ($text !== null && $sender !== null && lineCustomerBindCommand($text)) {
        // 指令不進訂單收件匣，LINE 重送時也不重開對話。
        if (empty($event['deliveryContext']['isRedelivery'])) {
            $linkEvents[] = ['type' => 'bind', 'sender' => $sender, 'message_id' => $id, 'text' => $text,
                'reply_token' => is_string($event['replyToken'] ?? null) ? $event['replyToken'] : null];
        }
        continue;
    }
    $source = 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26);
    $messages[] = [$id, $source, $sender, $text, $receivedAt, $unsentAt];
    if ($text !== null && linePriceListRequest($text)) {
        // LINE 重送的事件不再回（replyToken 多半已失效，也避免重複）；不交給綁定／訂購回覆，免得同一個 replyToken 被用兩次。
        if (is_string($event['replyToken'] ?? null) && empty($event['deliveryContext']['isRedelivery'])) {
            $priceListReplies[] = [$event['replyToken'], linePriceListMessages()];
        }
        continue;
    }
    if ($text !== null && is_string($event['replyToken'] ?? null)) $orderReplyTokens[$source] = $event['replyToken'];
    if ($text !== null && orderConfirmWord($text)) continue; // 等待綁定期間也能確認訂單。
    if ($text !== null && $sender !== null) $linkEvents[] = ['type' => 'text', 'sender' => $sender,
        'reply_token' => is_string($event['replyToken'] ?? null) ? $event['replyToken'] : null,
        'message_id' => $id, 'text' => $text];
}

// 等待回覆店名的客戶傳來的店名不進接單待辦。綁定流程出錯只記 log，訊息照常收件。
$replies = [];
if ($linkEvents && is_file(dirname(__DIR__) . '/lib/line-customer.php')) {
    require_once dirname(__DIR__) . '/lib/line-customer.php';
    try {
        $db = connectFarmDatabase();
        $linked = lineCustomerWebhook($db, $linkEvents);
        $replies = $linked['replies'];
        if ($linked['intercepted']) {
            $messages = array_values(array_filter($messages, fn($m) => !in_array($m[0], $linked['intercepted'], true)));
        }
    } catch (Throwable $e) {
        error_log('LINE customer link failed: ' . $e->getMessage());
    }
}

try {
    if ($messages || $audioJobs || $fileJobs) {
        $db ??= connectFarmDatabase();
        orderNotifyReady($db, true);
        orderDraftsReady($db, true);
        foreach ($profileUsers as $sender => $user) orderTargetSave($db, $sender, $user);
        $insert = $db->prepare("INSERT INTO line_inbox
            (message_id, source_id, sender_code, raw_text, received_at, unsent_at) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE raw_text = IF(VALUES(unsent_at) IS NOT NULL, NULL, raw_text),
                sender_code = IF(VALUES(unsent_at) IS NOT NULL, NULL, sender_code),
                unsent_at = COALESCE(unsent_at, VALUES(unsent_at))");
        $db->beginTransaction();
        foreach ($messages as $message) $insert->execute($message);
        // 訂購訊息用 reply（免額度）回覆辨識內容（lib/order-drafts.php）；同一位客戶連續傳的修正會合併成同一筆草稿再回覆。
        // 客戶回「確認」：記成客戶已確認。每則訊息最多回覆一次（line_order_acknowledgements 去重，LINE 重送不重複回）。
        foreach ($messages as [$messageId, $source, $sender, $text, $messageAt]) {
            if ($text === null || !isset($orderReplyTokens[$source])) continue;
            try {
                if ($sender !== null && orderConfirmWord($text)) {
                    // LINE 重送同一則「確認」不重複回覆
                    $seen = $db->prepare('SELECT 1 FROM line_order_confirmations WHERE confirm_message = ?');
                    $seen->execute([$messageId]);
                    if (!$seen->fetchColumn() && orderDraftConfirm($db, $sender, $messageId, $messageAt)) {
                        $replies[] = [$orderReplyTokens[$source], '已收到您的確認，謝謝！人員核對並預留後會通知您訂單編號。'];
                    }
                    continue;
                }
                $built = $sender !== null ? orderDraftForSender($db, $sender, $source) : null;
                $draft = $built['draft'] ?? null;
                $isOrder = isOrderText($db, $text);
                $followUp = $draft && !$draft['ordered'] && ($draft['merged_count'] ?? 1) > 1
                    && array_filter($draft['lines'] ?? [], fn($l) => !empty($l['sku_id']))
                    && inboxFilterOrderSignal($text, [], $built['product_names']) !== null;
                // 客戶回覆規格（「大箱」「5公斤」「2」）併進草稿後，再回一次辨識內容
                $specAnswer = $draft && !$draft['ordered'] && ($draft['merged_count'] ?? 1) > 1 && voiceSpecReply($text) !== null;
                if ($specAnswer) $followUp = true;
                if (!$isOrder && !$followUp) continue;
                $claim = $db->prepare('INSERT IGNORE INTO line_order_acknowledgements VALUES (?)');
                $claim->execute([$source]);
                if ($claim->rowCount() !== 1) continue;
                if (!$draft) {
                    $products = $db->query('SELECT sku_id, name, specification, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
                    $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
                    $fields = extractVoiceOrder($text, new DateTimeImmutable(substr((string)$messageAt, 0, 10)), $customers, $products);
                    $draft = ['customer_id' => $fields['customer_id'], 'lines' => $fields['lines'], 'date' => $fields['delivery_date'],
                        'delivery_address_text' => orderDraftAddress($text)];
                    $built = ['products' => array_column($products, null, 'sku_id'), 'customers' => array_column($customers, 'display_name', 'customer_id')];
                    // 已綁定客戶的 LINE 帳號：客戶與預設送貨地址照綁定帶入（和合併草稿一樣）。
                    if ($sender !== null && lineCustomerTablesReady($db)) {
                        $draft = lineCustomerApplyLink($draft + ['sender_code' => $sender],
                            array_column(lineCustomerLinkState($db)['links'], 'customer_id', 'sender_code'));
                    }
                }
                $default = customerDefaultAddress($db, $draft['customer_id'] ?? null);
                $replies[] = [$orderReplyTokens[$source], orderDraftReplyAll($built['siblings'] ?? [$draft], $draft, $built['products'],
                    $built['customers'], $default['address'] ?? null, $built['prices'] ?? orderDraftPrices($db))];
            } catch (Throwable $e) {
                error_log('LINE order reply skipped: ' . $e->getMessage());
            }
        }
        if ($audioJobs || $unsentIds) {
            // 尚未匯入 line-audio-jobs.sql 的資料庫只會略過語音，文字收件照常運作。
            $audioReady = (bool)$db->query("SELECT 1 FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'line_audio_jobs'")->fetchColumn();
            if ($audioReady) {
                // message_id 是主鍵：LINE 重送同一事件（isRedelivery）時不會重複排程。
                $queue = $db->prepare('INSERT IGNORE INTO line_audio_jobs
                    (message_id, source_id, sender_code, duration_ms, received_at) VALUES (?, ?, ?, ?, ?)');
                foreach ($audioJobs as $job) $queue->execute($job);
                $unsend = $db->prepare("UPDATE line_audio_jobs SET status = 'unsent', sender_code = NULL
                    WHERE message_id = ? AND status <> 'unsent'");
                // 客戶收回語音：尚未變成訂單的草稿一併刪除。
                $dropDraft = $db->prepare('DELETE FROM phone_inbox WHERE source_id = ?
                    AND NOT EXISTS (SELECT 1 FROM orders WHERE orders.source_id = phone_inbox.source_id)');
                foreach ($unsentIds as $id) {
                    $unsend->execute([$id]);
                    if ($unsend->rowCount()) $dropDraft->execute(['SRC-PHONE-' . substr(hash('sha256', 'line-audio:' . $id), 0, 24)]);
                }
            } elseif ($audioJobs) {
                error_log('LINE audio skipped: line_audio_jobs table missing');
            }
        }
        if ($fileJobs || $unsentIds) {
            // 尚未匯入 line-file-jobs.sql 的資料庫只會略過圖片／檔案。
            $fileReady = (bool)$db->query("SELECT 1 FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'line_file_jobs'")->fetchColumn();
            if ($fileReady) {
                $queue = $db->prepare('INSERT IGNORE INTO line_file_jobs
                    (message_id, kind, file_name, sender_code, received_at) VALUES (?, ?, ?, ?, ?)');
                foreach ($fileJobs as $job) $queue->execute($job);
                // 客戶收回：還沒保存的就不再下載；已經保存成傳真文件的保留（可能已經在辨識或成為訂單）。
                $unsend = $db->prepare("UPDATE line_file_jobs SET status = 'unsent', sender_code = NULL
                    WHERE message_id = ? AND status IN ('queued','retry','processing')");
                foreach ($unsentIds as $id) $unsend->execute([$id]);
            } elseif ($fileJobs) {
                error_log('LINE file skipped: line_file_jobs table missing');
            }
        }
        $db->commit();
        // 客戶收回語音：原始錄音也一併從 MinIO 刪掉（失敗只記 log，不影響回覆 LINE）。
        if ($unsentIds && is_file(dirname(__DIR__) . '/lib/object-storage.php')) {
            require_once dirname(__DIR__) . '/lib/object-storage.php';
            try {
                if (objectStorageEnabled()) {
                    foreach ($unsentIds as $id) {
                        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) objectDelete('voice/line/' . $id);
                    }
                }
            } catch (ObjectStorageException $e) {
                error_log('LINE audio object delete failed: ' . $e->getMessage());
            }
        }
    }
    echo '{"ok":true}';
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('LINE inbox storage failed: ' . $e->getCode());
    http_response_code(503);
    $replies = [];
}
// 價目表圖片不依賴資料庫：收件失敗（LINE 會重送）也照回，重送的那次不會再回。
foreach ($priceListReplies as [$replyToken, $priceMessages]) {
    if ($priceMessages) $replies[] = [$replyToken, $priceMessages];
}
// 綁定對話的回覆（replyToken 一次有效）：資料寫完才送，失敗只記 log，不影響回給 LINE 的狀態碼。
if ($replies || $profileUsers) {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}
if ($replies) {
    foreach ($replies as [$replyToken, $replyText]) {
        try {
            is_array($replyText) ? lineReplyMessages($replyToken, $replyText) : lineReply($replyToken, $replyText);
        } catch (Throwable $e) {
            error_log('LINE reply failed: ' . $e->getMessage());
        }
    }
}
// LINE 好友名稱：沒有或過舊才向 LINE 查，失敗只記 log。
if ($profileUsers && is_file(dirname(__DIR__) . '/lib/line-customer.php')) {
    require_once dirname(__DIR__) . '/lib/line-customer.php';
    try {
        lineRefreshProfiles($db ?? connectFarmDatabase(), $profileUsers);
    } catch (Throwable $e) {
        error_log('LINE profile refresh failed: ' . $e->getMessage());
    }
}
