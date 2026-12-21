<?php
declare(strict_types=1);
// LINE 帳號 ↔ 客戶對應（line_customer_links）與加好友綁定對話（line_customer_pending）。
// LINE userId 不直接保存，一律用 sender_code（sha256(userId) 前 12 碼，與 line_inbox 相同）。
// 綁定來源：
//   follow     客戶加好友或主動要求綁定後，回覆店名或客戶代碼並精準對應唯一客戶
//   workbench  工作台確認並預留 LINE／LINE 語音的單時記住，或在「LINE 帳號綁定」區塊手動指定
//   broadcast  工作台「群發邀請綁定」後 7 天內，尚未綁定的好友回覆完整店名或代碼（lib/line-broadcast.php）
require_once __DIR__ . '/fax-master-match.php';
require_once __DIR__ . '/line-broadcast.php';
require_once __DIR__ . '/inbox-filter.php';

const LINE_CUSTOMER_MAX_ATTEMPTS = 2;
// 等待回覆店名的期限：超過就不再攔截訊息，避免很久以後傳來的訂單被當成店名。
const LINE_CUSTOMER_WAIT_HOURS = 24;
// 店名回覆不會太長；超過這個長度或有換行的訊息視為訂單，照常進接單待辦（繼續等店名）。
const LINE_CUSTOMER_NAME_MAX_CHARS = 30;

function lineSenderCode(string $userId): string {
    return substr(hash('sha256', $userId), 0, 12);
}

/** 僅接受獨立指令，避免攔截「綁定客戶後明天要菠菜兩箱」等訂單。 */
function lineCustomerBindCommand(string $text): bool {
    return (bool)preg_match('/^綁定(?:客戶)?[。.!！?？]*$/uD', faxMatchText($text));
}

/**
 * 對應表是否已建立。$create = true 時自動建表（CREATE TABLE 會隱含 commit，必須在交易外呼叫）。
 * customers 的外鍵在舊資料庫建不起來時（例如字元集不同），改建沒有外鍵的版本，不影響既有資料。
 */
function lineCustomerTablesReady(PDO $db, bool $create = false): bool {
    $existing = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('line_customer_links', 'line_customer_pending')")->fetchAll(PDO::FETCH_COLUMN);
    if (count($existing) === 2) return true;
    if (!$create) return false;
    if (!in_array('line_customer_links', $existing, true)) {
        $columns = "sender_code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            customer_id VARCHAR(24) NOT NULL,
            source ENUM('follow','workbench','broadcast') NOT NULL,
            bind_message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            confirmed_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_line_customer_links_customer (customer_id)";
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS line_customer_links ($columns,
                CONSTRAINT fk_line_customer_links_customer FOREIGN KEY (customer_id)
                    REFERENCES customers (customer_id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            error_log('line_customer_links: 外鍵建立失敗，改建沒有外鍵的版本（' . $e->getCode() . '）');
            $db->exec("CREATE TABLE IF NOT EXISTS line_customer_links ($columns)
                ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS line_customer_pending (
        sender_code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        status ENUM('waiting','manual') NOT NULL DEFAULT 'waiting',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        last_text VARCHAR(200) NULL,
        started_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return true;
}

function lineCustomerName(string $displayName): string {
    return (string)preg_replace('/[（(]虛構[）)]$/u', '', $displayName);
}

function lineCustomerLabel(array $customer): string {
    return lineCustomerName($customer['display_name']) . '（' . $customer['customer_id'] . '）';
}

/**
 * 把客戶回覆的文字對到客戶主檔。
 * 回傳 ['customer' => 唯一精準對到的客戶或 null, 'candidates' => 最多 3 個可能的客戶]。
 * 精準：客戶代碼（不分大小寫、全半形，C4 = C04）或完整店名（不含「（虛構）」、空白）。
 */
function lineCustomerMatch(string $text, array $customers): array {
    $clean = faxMatchText($text);
    $clean = (string)preg_replace('/^(?:我是|我們是|這裡是|店名|客戶代碼|代碼|客戶)[:：]?/u', '', $clean);
    $clean = (string)preg_replace('/[。．.!！~～,，、]+$/u', '', $clean);
    if ($clean === '') return ['customer' => null, 'candidates' => []];
    $exact = [];
    if (preg_match('/^([a-z]+)0*(\d+)$/D', $clean, $code)) {
        foreach ($customers as $customer) {
            if (preg_match('/^([A-Za-z]+)0*(\d+)$/D', $customer['customer_id'], $id)
                && strtolower($id[1]) === $code[1] && $id[2] === $code[2]) $exact[$customer['customer_id']] = $customer;
        }
    }
    foreach ($customers as $customer) {
        if (faxMatchText(lineCustomerName($customer['display_name'])) === $clean
            || faxMatchText($customer['display_name']) === $clean) $exact[$customer['customer_id']] = $customer;
    }
    if (count($exact) === 1) return ['customer' => reset($exact), 'candidates' => []];
    if ($exact) return ['customer' => null, 'candidates' => array_slice(array_values($exact), 0, 3)];
    // 模糊：店名包含回覆的字（至少兩個字）或回覆包含完整店名，再加上傳真同一套相似度（faxNameSimilarity）。
    $candidates = [];
    if (mb_strlen($clean, 'UTF-8') >= 2) {
        foreach ($customers as $customer) {
            $name = faxMatchText(lineCustomerName($customer['display_name']));
            if ($name !== '' && (str_contains($name, $clean) || (mb_strlen($name, 'UTF-8') >= 2 && str_contains($clean, $name)))) {
                $candidates[$customer['customer_id']] = $customer;
            }
        }
        $scored = [];
        foreach ($customers as $order => $customer) {
            if (isset($candidates[$customer['customer_id']])) continue;
            $score = faxNameSimilarity($clean, faxMatchText(lineCustomerName($customer['display_name'])));
            if ($score >= 0.6) $scored[] = [$score, $order, $customer];
        }
        usort($scored, fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        foreach ($scored as [, , $customer]) $candidates[$customer['customer_id']] = $customer;
    }
    return ['customer' => null, 'candidates' => array_slice(array_values($candidates), 0, 3)];
}

function lineCustomerFindLink(PDO $db, string $sender): array|false {
    $stmt = $db->prepare("SELECT l.sender_code, l.customer_id, l.source, l.bind_message_id, c.display_name
        FROM line_customer_links l JOIN customers c USING (customer_id) WHERE l.sender_code = ?");
    $stmt->execute([$sender]);
    $link = $stmt->fetch();
    $stmt->closeCursor();
    return $link;
}

/**
 * webhook 的綁定流程。$events 依 LINE 送來的順序，每筆：
 *   ['type' => 'follow'|'unfollow'|'text'|'bind', 'sender' => sender_code, 'reply_token' => ?string,
 *    'message_id' => ?string, 'text' => ?string]
 * 回傳 ['intercepted' => [不進接單待辦的 message_id], 'replies' => [[replyToken, 文字], ...]]。
 * 這裡只寫對應表與等待狀態；回覆由 webhook 在資料寫完後用 lineReply() 送出。
 */
function lineCustomerWebhook(PDO $db, array $events): array {
    $intercepted = [];
    $replies = [];
    $startsBinding = (bool)array_filter($events, fn($e) => in_array($e['type'], ['follow', 'bind'], true));
    // 群發邀請後的綁定期限內：尚未綁定的好友回覆完整店名／代碼也能綁定（source = 'broadcast'）。
    $broadcastOpen = array_filter($events, fn($e) => $e['type'] === 'text') && lineBroadcastWindowOpen($db);
    if (!lineCustomerTablesReady($db, $startsBinding || $broadcastOpen)) return ['intercepted' => [], 'replies' => []];
    if ($broadcastOpen) lineCustomerSourceUpgrade($db);
    $customers = null;
    $loadCustomers = function () use ($db, &$customers): array {
        return $customers ??= $db->query("SELECT customer_id, display_name FROM customers ORDER BY customer_id")->fetchAll();
    };
    $pendingOf = $db->prepare("SELECT *, started_at < NOW() - INTERVAL " . LINE_CUSTOMER_WAIT_HOURS . " HOUR AS expired
        FROM line_customer_pending WHERE sender_code = ?");
    foreach ($events as $event) {
        $sender = $event['sender'];
        if ($event['type'] === 'unfollow') {
            // 封鎖／刪除好友：結束等待（已綁定的對應保留，重新加好友時直接歡迎）。
            $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ? AND status = 'waiting'")->execute([$sender]);
            continue;
        }
        $command = $event['type'] === 'bind';
        if ($command || $event['type'] === 'follow') {
            if ($command) {
                $pendingOf->execute([$sender]);
                $pending = $pendingOf->fetch();
                $pendingOf->closeCursor();
                if ($pending && $pending['last_message_id'] === $event['message_id']) continue;
            }
            $link = lineCustomerFindLink($db, $sender);
            if ($link) {
                $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ?")->execute([$sender]);
                $replies[] = [$event['reply_token'], ($command ? '' : '歡迎回來！') . '這個 LINE 帳號已綁定：' . lineCustomerLabel($link)
                    . '。之後直接傳訂單即可。'];
                continue;
            }
            if ($command && $pending && $pending['status'] === 'manual') {
                $replies[] = [$event['reply_token'], '您的綁定申請已轉交人工確認，無需重複申請。您仍可直接傳送訂單。'];
                continue;
            }
            // 已在等待時只重送說明，保留前一次輸入、錯誤次數與原有期限。
            if (!$command || !$pending || $pending['expired']) {
                $db->prepare("INSERT INTO line_customer_pending (sender_code, status, attempts, last_message_id, started_at)
                    VALUES (?, 'waiting', 0, ?, NOW()) ON DUPLICATE KEY UPDATE status = 'waiting', attempts = 0,
                    last_message_id = VALUES(last_message_id), last_text = NULL, started_at = NOW()")
                    ->execute([$sender, $event['message_id']]);
            }
            $replies[] = [$event['reply_token'], '您好，這裡是邪惡水果農產公司。請回覆您的店名或客戶代碼（例如：木棉食堂 或 C04），我們會幫您綁定帳號。'];
            continue;
        }
        // 文字訊息
        $pendingOf->execute([$sender]);
        $pending = $pendingOf->fetch();
        $pendingOf->closeCursor();
        if ($pending && $pending['last_message_id'] === $event['message_id']) {
            // LINE 重送已處理過的店名回覆：不重複計次、不進待辦、不再回覆。
            $intercepted[] = $event['message_id'];
            continue;
        }
        if (!$pending || $pending['status'] !== 'waiting') {
            $link = $pending ? false : lineCustomerFindLink($db, $sender);
            if ($link && $link['bind_message_id'] === $event['message_id']) $intercepted[] = $event['message_id'];
            // 群發邀請後：沒有綁定、也不在等待／待人工確認的人，整句精準對到唯一客戶才綁定；
            // 其他訊息（訂單、部分店名）照常進接單待辦，不回覆、不計失敗。已綁定的人不改綁。
            if (!$pending && !$link && $broadcastOpen) {
                $customer = lineBroadcastMatch((string)$event['text'], $loadCustomers());
                if ($customer) {
                    $bind = $db->prepare("INSERT IGNORE INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at)
                        VALUES (?, ?, 'broadcast', ?, NOW())");
                    $bind->execute([$sender, $customer['customer_id'], $event['message_id']]);
                    if (!$bind->rowCount()) continue; // 同時有人在工作台綁好了：不改綁，照常進待辦。
                    $intercepted[] = $event['message_id'];
                    $replies[] = [$event['reply_token'], '已綁定：' . lineCustomerLabel($customer) . '。之後直接傳訂單即可。'];
                }
            }
            continue;
        }
        if ($pending['expired']) {
            $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ? AND status = 'waiting'")->execute([$sender]);
            continue;
        }
        $text = trim((string)$event['text']);
        if (mb_strlen($text, 'UTF-8') > LINE_CUSTOMER_NAME_MAX_CHARS || preg_match('/[\r\n]/', $text)
            || in_array($text, ['查詢訂單', '訂購須知', '服務店面'], true)) {
            continue; // 看起來是訂單：照常進接單待辦，繼續等店名。
        }
        $match = lineCustomerMatch($text, $loadCustomers());
        if (!$match['customer'] && inboxFilterOrderSignal($text, []) !== null) continue;
        $intercepted[] = $event['message_id'];
        $link = lineCustomerFindLink($db, $sender);
        if ($link) {
            // 等待期間工作台已經綁好：這則仍當作店名回覆，不重複綁定。
            $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ?")->execute([$sender]);
            $replies[] = [$event['reply_token'], '這個 LINE 帳號已綁定：' . lineCustomerLabel($link) . '。之後直接傳訂單即可。'];
            continue;
        }
        $lastText = mb_substr(($pending['last_text'] ? $pending['last_text'] . ' / ' : '') . $text, -200, null, 'UTF-8');
        if ($match['customer']) {
            $customer = $match['customer'];
            $db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, bind_message_id, confirmed_at)
                VALUES (?, ?, 'follow', ?, NOW())")->execute([$sender, $customer['customer_id'], $event['message_id']]);
            $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ?")->execute([$sender]);
            $replies[] = [$event['reply_token'], '已綁定：' . lineCustomerLabel($customer) . '。之後直接傳訂單即可。'];
            continue;
        }
        $attempts = (int)$pending['attempts'] + 1;
        if ($attempts >= LINE_CUSTOMER_MAX_ATTEMPTS) {
            $db->prepare("UPDATE line_customer_pending SET status = 'manual', attempts = ?, last_message_id = ?, last_text = ?
                WHERE sender_code = ?")->execute([$attempts, $event['message_id'], $lastText, $sender]);
            $replies[] = [$event['reply_token'], '已轉交人工確認，我們會盡快幫您綁定。之後可以直接傳訂單。'];
            continue;
        }
        $db->prepare("UPDATE line_customer_pending SET attempts = ?, last_message_id = ?, last_text = ? WHERE sender_code = ?")
            ->execute([$attempts, $event['message_id'], $lastText, $sender]);
        if ($match['candidates']) {
            $replies[] = [$event['reply_token'], "找不到完全相同的店名，請問是以下哪一家？\n"
                . implode("\n", array_map(fn($c) => '・' . lineCustomerLabel($c), $match['candidates']))
                . "\n請回覆客戶代碼（例如：" . $match['candidates'][0]['customer_id'] . '）確認。'];
        } else {
            $replies[] = [$event['reply_token'], '找不到「' . mb_substr($text, 0, 20, 'UTF-8')
                . '」這個店名或客戶代碼，請再確認一次（例如：木棉食堂 或 C04）。'];
        }
    }
    return ['intercepted' => $intercepted, 'replies' => $replies];
}

/**
 * 用 LINE reply API 回覆（POST /v2/bot/message/reply；replyToken 只能用一次，收到事件後要盡快回）。
 * 沒有設定 OO_FARM_LINE_CHANNEL_ACCESS_TOKEN 時略過；失敗只記 log，不影響 webhook 回 200。
 * 測試可用 OO_FARM_LINE_API 指到假 LINE（預設 https://api.line.me）。
 */
function lineReply(?string $replyToken, string $text): bool {
    return lineReplyMessages($replyToken, [['type' => 'text', 'text' => $text]]);
}

/** reply 任意 LINE 訊息物件（最多 5 則，例如價目表圖片＋說明文字）。 */
function lineReplyMessages(?string $replyToken, array $messages): bool {
    $token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
    if (!$token) {
        error_log('LINE reply skipped: OO_FARM_LINE_CHANNEL_ACCESS_TOKEN 未設定');
        return false;
    }
    if (!$replyToken || !$messages) return false;
    $base = rtrim(getenv('OO_FARM_LINE_API') ?: 'https://api.line.me', '/');
    $body = json_encode(['replyToken' => $replyToken, 'messages' => array_slice(array_values($messages), 0, 5)],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $curl = curl_init($base . '/v2/bot/message/reply');
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false || $status !== 200) {
        error_log('LINE reply failed: HTTP ' . $status . ($response === false ? ' ' . curl_error($curl) : ''));
        return false;
    }
    return true;
}

/** 已綁定的 LINE 帳號與等待中／待人工確認的帳號（工作台「LINE 帳號綁定」區塊）。 */
function lineCustomerLinkState(PDO $db): array {
    if (!lineCustomerTablesReady($db)) return ['links' => [], 'pending' => []];
    $links = $db->query("SELECT l.sender_code, l.customer_id, c.display_name, l.source, l.confirmed_at, l.updated_at
        FROM line_customer_links l JOIN customers c USING (customer_id)
        ORDER BY l.updated_at DESC, l.sender_code LIMIT 200")->fetchAll();
    $pending = $db->query("SELECT sender_code, status, attempts, last_text, started_at, updated_at
        FROM line_customer_pending WHERE status = 'manual'
           OR started_at >= NOW() - INTERVAL " . LINE_CUSTOMER_WAIT_HOURS . " HOUR
        ORDER BY updated_at DESC LIMIT 50")->fetchAll();
    return ['links' => $links, 'pending' => $pending];
}

/**
 * 訂單本身還沒有客戶（尚未預留）時，用 LINE 綁定的客戶帶入並標記 customer_from_link。
 * $source 需要 sender_code 與 order_customer（訂單上的客戶）；訊息內容擷取到的客戶和綁定不同時記在 customer_link_conflict。
 */
function lineCustomerApplyLink(array $source, array $linkBySender): array {
    $orderCustomer = $source['order_customer'] ?? null;
    unset($source['order_customer']);
    $sender = $source['sender_code'] ?? null;
    if ($orderCustomer !== null || !$sender || !isset($linkBySender[$sender])) return $source;
    $linked = $linkBySender[$sender];
    if (!empty($source['customer_id']) && $source['customer_id'] !== $linked) {
        $source['customer_link_conflict'] = $source['customer_id'];
    }
    $source['customer_id'] = $linked;
    $source['customer_from_link'] = true;
    if (!empty($source['review_note'])) {
        // 客戶已由綁定帶入，不必再提醒確認客戶。
        $note = (string)preg_replace('/確認客戶代碼或店名(?:（[^）]*）)?、?/u', '', $source['review_note']);
        $source['review_note'] = $note === '待人工核對：。' ? '已擷取主要欄位，請對照逐字稿確認。'
            : str_replace('、。', '。', $note);
    }
    return $source;
}

/** 某筆 LINE 文字／LINE 語音來源的 sender_code；不是 LINE 來的（例如電話錄音）回傳 null。 */
function lineSourceSender(PDO $db, string $sourceId): ?string {
    if (str_starts_with($sourceId, 'SRC-LINE-')) {
        $stmt = $db->prepare("SELECT sender_code FROM line_inbox WHERE source_id = ?");
    } elseif (str_starts_with($sourceId, 'SRC-PHONE-')) {
        if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name = 'line_audio_jobs'")->fetchColumn()) return null;
        $stmt = $db->prepare("SELECT sender_code FROM line_audio_jobs WHERE source_id = ?");
    } else {
        return null;
    }
    $stmt->execute([$sourceId]);
    $sender = $stmt->fetchColumn();
    return is_string($sender) && preg_match('/^[a-f0-9]{12}$/D', $sender) ? $sender : null;
}

/**
 * 工作台「確認並預留」LINE／LINE 語音的單時記住客戶：還沒有對應才寫入（source=workbench）；
 * 已有對應但選了不同客戶時不覆蓋（前端提示是否更新）。表要先在交易外用 lineCustomerTablesReady($db, true) 建好。
 */
function lineCustomerRemember(PDO $db, string $sourceId, string $customerId): void {
    $sender = lineSourceSender($db, $sourceId);
    if (!$sender || !lineCustomerTablesReady($db)) return;
    $db->prepare("INSERT IGNORE INTO line_customer_links (sender_code, customer_id, source, confirmed_at)
        VALUES (?, ?, 'workbench', NOW())")->execute([$sender, $customerId]);
    // 工作台已經對上客戶：等待中／待人工確認的對話一併結束。
    $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ?")->execute([$sender]);
}

/** 工作台手動指定或更新對應（source=workbench）。 */
function lineCustomerSetLink(PDO $db, string $sender, string $customerId): void {
    $find = $db->prepare("SELECT customer_id FROM customers WHERE customer_id = ?");
    $find->execute([$customerId]);
    $customerId = $find->fetchColumn();
    if (!$customerId) throw new DomainException('請選擇要對應的客戶。');
    // 只能綁定傳過訊息、加過好友或已綁定的 LINE 帳號。
    $tables = ['line_customer_links', 'line_customer_pending', 'line_inbox'];
    if ($db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name = 'line_audio_jobs'")->fetchColumn()) $tables[] = 'line_audio_jobs';
    $stmt = $db->prepare('SELECT EXISTS (' . implode(' UNION ', array_map(fn($t) => "SELECT 1 FROM $t WHERE sender_code = ?", $tables)) . ')');
    $stmt->execute(array_fill(0, count($tables), $sender));
    if (!$stmt->fetchColumn()) throw new DomainException('找不到這個 LINE 帳號的訊息紀錄。請重新讀取。');
    $db->prepare("INSERT INTO line_customer_links (sender_code, customer_id, source, confirmed_at) VALUES (?, ?, 'workbench', NOW())
        ON DUPLICATE KEY UPDATE customer_id = VALUES(customer_id), source = 'workbench', confirmed_at = NOW()")
        ->execute([$sender, $customerId]);
    $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ?")->execute([$sender]);
}

/** 解除綁定（或移除待人工確認）：之後這個 LINE 帳號的單不再自動帶客戶，已建立的訂單不受影響。 */
function lineCustomerUnlink(PDO $db, string $sender): void {
    $stmt = $db->prepare("DELETE FROM line_customer_links WHERE sender_code = ?");
    $stmt->execute([$sender]);
    $cleared = $db->prepare("DELETE FROM line_customer_pending WHERE sender_code = ? AND status = 'manual'");
    $cleared->execute([$sender]);
    if (!$stmt->rowCount() && !$cleared->rowCount()) {
        throw new DomainException('這個 LINE 帳號目前沒有綁定，可能已經解除了。請重新讀取。');
    }
}

/**
 * LINE 好友名稱（顯示名稱）：webhook 收到事件時用 Get profile API 抓，存在 line_profiles（只存 sender_code 與名稱，不存 userId）。
 * 名稱沒有或超過 LINE_PROFILE_REFRESH_DAYS 天才重抓；失敗只記 log。
 */
const LINE_PROFILE_REFRESH_DAYS = 3;

function lineProfilesReady(PDO $db, bool $create = false): bool {
    $exists = (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name = 'line_profiles'")->fetchColumn();
    if ($exists || !$create) return $exists;
    $db->exec("CREATE TABLE IF NOT EXISTS line_profiles (
        sender_code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        display_name VARCHAR(100) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return true;
}

function lineFetchDisplayName(string $userId): ?string {
    $token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
    if (!$token || !preg_match('/^U[0-9a-f]{32}$/D', $userId)) return null;
    $base = rtrim(getenv('OO_FARM_LINE_API') ?: 'https://api.line.me', '/');
    $curl = curl_init($base . '/v2/bot/profile/' . $userId);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false || $status !== 200) {
        error_log('LINE profile failed: HTTP ' . $status);
        return null;
    }
    $name = json_decode((string)$response, true)['displayName'] ?? null;
    return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 100) : null;
}

/** $users: sender_code => userId。只抓還沒有名稱或名稱過舊的。 */
function lineRefreshProfiles(PDO $db, array $users): void {
    if (!$users || !getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN')) return;
    lineProfilesReady($db, true);
    $fresh = $db->prepare("SELECT 1 FROM line_profiles WHERE sender_code = ?
        AND updated_at >= NOW() - INTERVAL " . LINE_PROFILE_REFRESH_DAYS . " DAY");
    $save = $db->prepare("INSERT INTO line_profiles (sender_code, display_name) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), updated_at = CURRENT_TIMESTAMP");
    foreach (array_slice($users, 0, 10, true) as $sender => $userId) {
        $fresh->execute([$sender]);
        if ($fresh->fetchColumn()) continue;
        $name = lineFetchDisplayName($userId);
        if ($name !== null) $save->execute([$sender, $name]);
    }
}

/** sender_code => LINE 好友名稱 */
function lineProfileNames(PDO $db): array {
    if (!lineProfilesReady($db)) return [];
    return $db->query("SELECT sender_code, display_name FROM line_profiles")->fetchAll(PDO::FETCH_KEY_PAIR);
}
