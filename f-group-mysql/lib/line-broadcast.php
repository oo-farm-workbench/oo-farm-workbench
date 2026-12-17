<?php
declare(strict_types=1);
// 群發邀請既有好友綁定客戶（工作台「LINE 帳號綁定」區塊的「群發邀請綁定」，api.php action=line_broadcast_invite）。
// 用 LINE Messaging API broadcast 發給官方帳號的所有好友，記錄在 line_broadcasts。
// 最近一次成功群發後 LINE_BROADCAST_BIND_DAYS 天內，尚未綁定的好友回覆完整店名或客戶代碼就自動綁定
// （lineCustomerWebhook，source = 'broadcast'）；其他訊息照常進接單待辦。

const LINE_BROADCAST_DEFAULT_MESSAGE = '您好，這裡是 OOO農產接單。為了之後幫您自動對應訂單，請回覆您的店名或客戶代碼'
    . '（例如：木棉食堂 或 C04）。已經回覆過的請忽略，謝謝！';
// 誤點兩次防護：這段時間內已送出（或送出中）就擋下。
const LINE_BROADCAST_COOLDOWN_MINUTES = 10;
// 群發後多久內回覆店名會自動綁定。
const LINE_BROADCAST_BIND_DAYS = 7;
// LINE 文字訊息上限 5000 字。
const LINE_BROADCAST_MAX_CHARS = 5000;

/** line_broadcasts 是否已建立；$create = true 時自動建表（隱含 commit，必須在交易外呼叫）。 */
function lineBroadcastTableReady(PDO $db, bool $create = false): bool {
    $exists = (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name = 'line_broadcasts'")->fetchColumn();
    if ($exists || !$create) return $exists;
    $db->exec("CREATE TABLE IF NOT EXISTS line_broadcasts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message TEXT NOT NULL,
        status ENUM('sending','sent','failed') NOT NULL DEFAULT 'sending',
        sent_at DATETIME NOT NULL,
        finished_at DATETIME NULL,
        retry_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        http_status SMALLINT UNSIGNED NULL,
        error VARCHAR(500) NULL,
        INDEX idx_line_broadcasts_status (status, sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return true;
}

/**
 * 舊版 line_customer_links.source 只有 follow／workbench：補上 broadcast（ALTER 隱含 commit，必須在交易外呼叫）。
 * 表還不存在時不處理（之後由 lineCustomerTablesReady 直接建新版）。
 */
function lineCustomerSourceUpgrade(PDO $db): void {
    $type = $db->query("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'line_customer_links' AND column_name = 'source'")->fetchColumn();
    if (!is_string($type) || str_contains($type, "'broadcast'")) return;
    $db->exec("ALTER TABLE line_customer_links MODIFY source ENUM('follow','workbench','broadcast') NOT NULL");
}

function lineBroadcastUuid(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/** LINE 回非 2xx 時翻成給工作台看的中文。$lineMessage 是 LINE 回應的 message 欄位。 */
function lineBroadcastError(int $status, string $lineMessage): string {
    $detail = $lineMessage !== '' ? '（LINE：' . mb_substr($lineMessage, 0, 120, 'UTF-8') . '）' : '';
    if ($status === 0) {
        return '連不上 LINE 伺服器（逾時或網路錯誤），無法確認是否已送出。稍後可以再按一次，'
            . '系統會帶同一個防重送代碼，LINE 不會重複發送。';
    }
    if ($status === 429) {
        return stripos($lineMessage, 'monthly limit') !== false
            ? '本月的 LINE 訊息額度已用完，這次沒有送出。請到 LINE Official Account Manager 確認方案與用量，或下個月再試。' . $detail
            : 'LINE 暫時限制發送頻率（請求太多），這次沒有送出。請過幾分鐘再試。' . $detail;
    }
    return match (true) {
        $status === 401 => 'LINE Channel access token 無效或已過期，這次沒有送出。請更新 OO_FARM_LINE_CHANNEL_ACCESS_TOKEN。' . $detail,
        $status === 403 => '這個 LINE 官方帳號沒有群發權限（方案不支援或額度不足），這次沒有送出。'
            . '請到 LINE Official Account Manager 確認方案與訊息額度。' . $detail,
        $status === 400 => 'LINE 拒絕這則訊息（內容格式不符），這次沒有送出。請檢查訊息內容。' . $detail,
        $status >= 500 => 'LINE 伺服器暫時故障（HTTP ' . $status . '），這次沒有送出。請稍後再試。' . $detail,
        default => 'LINE 群發失敗（HTTP ' . $status . '），這次沒有送出。' . $detail,
    };
}

/**
 * 呼叫 LINE broadcast API。回傳 ['status' => HTTP 狀態（連線失敗為 0）, 'request_id' => ?string, 'message' => LINE 錯誤訊息]。
 * 測試可用 OO_FARM_LINE_API 指到假 LINE（預設 https://api.line.me）。
 */
function lineBroadcastPost(string $token, string $retryKey, string $text): array {
    $base = rtrim(getenv('OO_FARM_LINE_API') ?: 'https://api.line.me', '/');
    $body = json_encode(['messages' => [['type' => 'text', 'text' => $text]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $headers = [];
    $curl = curl_init($base . '/v2/bot/message/broadcast');
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'X-Line-Retry-Key: ' . $retryKey],
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            return strlen($line);
        }]);
    $response = curl_exec($curl);
    if ($response === false) {
        error_log('LINE broadcast failed: ' . curl_error($curl));
        return ['status' => 0, 'request_id' => null, 'message' => ''];
    }
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $decoded = json_decode((string)$response, true);
    $message = is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : '';
    // 409：同一個 retry key 先前已被 LINE 接受（上次逾時但其實送出了），以原本的 request id 為準。
    $requestId = $status === 409 ? ($headers['x-line-accepted-request-id'] ?? null) : ($headers['x-line-request-id'] ?? null);
    return ['status' => $status, 'request_id' => is_string($requestId) ? substr($requestId, 0, 64) : null, 'message' => $message];
}

/**
 * 群發邀請：寫一筆 line_broadcasts，呼叫 LINE，依結果更新狀態。
 * 失敗（含 LINE 回非 2xx）會記錄後丟 DomainException（中文說明）。必須在交易外呼叫。
 */
function lineBroadcastSend(PDO $db, string $message): array {
    $message = trim(str_replace("\r\n", "\n", $message));
    if ($message === '') throw new DomainException('請輸入要群發的訊息。');
    if (mb_strlen($message, 'UTF-8') > LINE_BROADCAST_MAX_CHARS) {
        throw new DomainException('訊息太長：LINE 一則文字最多 ' . LINE_BROADCAST_MAX_CHARS . ' 字。');
    }
    $token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
    if (!$token) {
        throw new DomainException('尚未設定 LINE Channel access token（OO_FARM_LINE_CHANNEL_ACCESS_TOKEN），無法群發。請先在伺服器設定後再試。');
    }
    lineBroadcastTableReady($db, true);
    // 群發後客戶回覆店名會以 source = 'broadcast' 綁定：先把舊版對應表升級好。
    lineCustomerSourceUpgrade($db);
    // 兩個分頁同時按：用具名鎖確保只有一個請求能通過「10 分鐘內不可重複」的檢查。
    if (!(int)$db->query("SELECT GET_LOCK('oo_farm_line_broadcast', 5)")->fetchColumn()) {
        throw new DomainException('另一個群發正在送出，請稍候再重新讀取。');
    }
    try {
        $recent = $db->query("SELECT id, sent_at, status, message, retry_key, http_status FROM line_broadcasts
            WHERE sent_at >= NOW() - INTERVAL " . LINE_BROADCAST_COOLDOWN_MINUTES . " MINUTE
            ORDER BY id DESC")->fetchAll();
        foreach ($recent as $row) {
            if ($row['status'] !== 'failed') {
                throw new DomainException(sprintf('%s 已經%s一次群發，%d 分鐘內不能重複發送（避免誤點兩次）。請稍後再試。',
                    substr($row['sent_at'], 11, 5), $row['status'] === 'sent' ? '送出' : '在送出', LINE_BROADCAST_COOLDOWN_MINUTES));
            }
        }
        // 上一次是連線逾時（不確定 LINE 有沒有收到）且內容相同：沿用同一個 retry key，LINE 會擋掉重複發送。
        $retryKey = null;
        if ($recent && $recent[0]['http_status'] === null && $recent[0]['message'] === $message) $retryKey = $recent[0]['retry_key'];
        $retryKey ??= lineBroadcastUuid();
        $db->prepare("INSERT INTO line_broadcasts (message, status, sent_at, retry_key) VALUES (?, 'sending', NOW(), ?)")
            ->execute([$message, $retryKey]);
        $id = (int)$db->lastInsertId();
    } finally {
        $db->query("SELECT RELEASE_LOCK('oo_farm_line_broadcast')")->fetchAll();
    }
    $result = lineBroadcastPost($token, $retryKey, $message);
    $ok = ($result['status'] >= 200 && $result['status'] < 300) || $result['status'] === 409;
    $error = $ok ? null : lineBroadcastError($result['status'], $result['message']);
    $db->prepare("UPDATE line_broadcasts SET status = ?, finished_at = NOW(), request_id = ?, http_status = ?, error = ? WHERE id = ?")
        ->execute([$ok ? 'sent' : 'failed', $result['request_id'], $result['status'] ?: null,
            $error === null ? null : mb_substr($error, 0, 500, 'UTF-8'), $id]);
    if (!$ok) throw new DomainException($error);
    return lineBroadcastLast($db) ?? [];
}

/** 最近一次群發（工作台顯示上次群發時間與狀態）。 */
function lineBroadcastLast(PDO $db): ?array {
    if (!lineBroadcastTableReady($db)) return null;
    $row = $db->query("SELECT id, message, status, sent_at, finished_at, request_id, http_status, error,
            IF(status = 'sent', sent_at + INTERVAL " . LINE_BROADCAST_BIND_DAYS . " DAY, NULL) AS bind_until,
            (status = 'sent' AND sent_at >= NOW() - INTERVAL " . LINE_BROADCAST_BIND_DAYS . " DAY) AS bind_open
        FROM line_broadcasts ORDER BY id DESC LIMIT 1")->fetch();
    if (!$row) return null;
    $row['bind_open'] = (bool)$row['bind_open'];
    return $row;
}

/** 工作台 state：群發設定與上次紀錄。 */
function lineBroadcastState(PDO $db): array {
    return ['ready' => (bool)getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN'), 'default_message' => LINE_BROADCAST_DEFAULT_MESSAGE,
        'cooldown_minutes' => LINE_BROADCAST_COOLDOWN_MINUTES, 'bind_days' => LINE_BROADCAST_BIND_DAYS,
        'last' => lineBroadcastLast($db)];
}

/** 最近一次成功群發是否還在綁定期限內（webhook 用）。 */
function lineBroadcastWindowOpen(PDO $db): bool {
    if (!lineBroadcastTableReady($db)) return false;
    return (bool)$db->query("SELECT 1 FROM line_broadcasts WHERE status = 'sent'
        AND sent_at >= NOW() - INTERVAL " . LINE_BROADCAST_BIND_DAYS . " DAY LIMIT 1")->fetchColumn();
}

/** 比對用：全半形統一、小寫，去掉所有空白、標點與符號。 */
function lineBroadcastKey(string $text): string {
    return mb_strtolower((string)preg_replace('/[\p{Z}\s\p{P}\p{S}]+/u', '', mb_convert_kana($text, 'as', 'UTF-8')), 'UTF-8');
}

/**
 * 群發後的回覆：整句去掉空白、標點與常見客套（您好、我是、這裡是、謝謝……）後剩下的文字。
 */
function lineBroadcastReplyText(string $text): string {
    $clean = lineBroadcastKey($text);
    $prefix = '/^(?:您好|你好|妳好|哈囉|哈啰|嗨|hi|hello|安安|老闆好|老闆娘好|老闆|早安|午安|晚安|不好意思|'
        . '我們這裡是|我們是|我是|這裡是|這邊是|這是|店名是|店名|客戶代碼是|客戶代碼|代碼是|代碼|客戶是)/u';
    $suffix = '/(?:謝謝您|謝謝你|謝謝|感謝您|感謝|多謝|thanks|thx|喔|哦|唷|呦|囉|喲|啦|呀)$/u';
    do {
        $before = $clean;
        $clean = (string)preg_replace($prefix, '', $clean);
        $clean = (string)preg_replace($suffix, '', $clean);
    } while ($clean !== $before && $clean !== '');
    return $clean;
}

/**
 * 群發後的回覆只在整句精準對到「唯一」客戶時綁定：客戶代碼（C4 = C04）或完整店名（不含「（虛構）」、空白、標點）。
 * 原句與去掉客套後的句子都比對（店名本身以「早安」之類開頭也能對到）。部分店名、訂單內容一律回傳 null。
 */
function lineBroadcastMatch(string $text, array $customers): ?array {
    $forms = array_values(array_unique(array_filter([lineBroadcastKey($text), lineBroadcastReplyText($text)], 'strlen')));
    if (!$forms) return null;
    $exact = [];
    foreach ($forms as $form) {
        if (preg_match('/^([a-z]+)0*(\d+)$/D', $form, $code)) {
            foreach ($customers as $customer) {
                if (preg_match('/^([A-Za-z]+)0*(\d+)$/D', $customer['customer_id'], $id)
                    && strtolower($id[1]) === $code[1] && $id[2] === $code[2]) $exact[$customer['customer_id']] = $customer;
            }
        }
        foreach ($customers as $customer) {
            $name = lineBroadcastKey(lineCustomerName($customer['display_name']));
            if ($name !== '' && ($name === $form || lineBroadcastKey($customer['display_name']) === $form)) {
                $exact[$customer['customer_id']] = $customer;
            }
        }
    }
    return count($exact) === 1 ? reset($exact) : null;
}
