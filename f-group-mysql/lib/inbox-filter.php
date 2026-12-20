<?php
declare(strict_types=1);
/**
 * 接單待辦過濾：LINE／電話來源不像訂單時，不顯示在待辦，改放「已過濾」區，可以放回待辦。
 * 1. 先看「像訂單」的訊號，有任何一個就一定留在待辦（真的訂單絕不濾掉）：
 *    擷取到商品或數量、文字裡有商品名稱、「數字＋單位」（兩箱、5kg、3斤…）、日期／交期（12/25、明天、週五…）、
 *    改單／取消／追加用語（改、取消、不要了、追加、加訂、再來、照舊、同上…）、下單用語（下單、我要訂…）。
 * 2. 沒有訂單訊號時：
 *    - 含過濾關鍵字（菜單、價目表、rich menu 的「查詢訂單」「服務店面」「訂購須知」…）→ 已過濾（顯示關鍵字）
 *    - 只回店名或客戶代碼（綁定回覆，例如「青禾」「C04」）→ 已過濾（綁定回覆）
 *    - 其他（寒暄、謝謝、詢價、客服問題、空白／貼圖說明）→ 已過濾（沒有商品或數量）
 * 已建立訂單、放回待辦過、客戶已收回的訊息一律不過濾。
 * 關鍵字存在 inbox_filter_keywords；表還沒建立時用預設關鍵字。放回待辦的來源記在 inbox_filter_keep。
 */
const INBOX_FILTER_DEFAULT_KEYWORDS = ['菜單', '價目表', '價格表', '報價', '測試', 'test', '查詢訂單', '服務店面', '訂購須知'];
const INBOX_FILTER_RULE_LABELS = ['keyword' => '關鍵字', 'binding_reply' => '綁定回覆（店名／客戶代碼）',
    'no_order' => '沒有商品或數量'];

function inboxFilterTablesReady(PDO $db, bool $create = false): bool {
    $existing = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('inbox_filter_keywords', 'inbox_filter_keep')")->fetchAll(PDO::FETCH_COLUMN);
    if (count($existing) === 2) return true;
    if (!$create) return false;
    $db->exec("CREATE TABLE IF NOT EXISTS inbox_filter_keywords (
        keyword VARCHAR(20) NOT NULL PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS inbox_filter_keep (
        source_id VARCHAR(40) CHARACTER SET ascii PRIMARY KEY,
        kept_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    if (!in_array('inbox_filter_keywords', $existing, true)) {
        $seed = $db->prepare("INSERT IGNORE INTO inbox_filter_keywords (keyword) VALUES (?)");
        foreach (INBOX_FILTER_DEFAULT_KEYWORDS as $keyword) $seed->execute([$keyword]);
    }
    return true;
}

function inboxFilterKeywords(PDO $db): array {
    if (!inboxFilterTablesReady($db)) return INBOX_FILTER_DEFAULT_KEYWORDS;
    return $db->query("SELECT keyword FROM inbox_filter_keywords ORDER BY created_at, keyword")->fetchAll(PDO::FETCH_COLUMN);
}

function inboxFilterKept(PDO $db): array {
    if (!inboxFilterTablesReady($db)) return [];
    return array_flip($db->query("SELECT source_id FROM inbox_filter_keep")->fetchAll(PDO::FETCH_COLUMN));
}

/** 命中的關鍵字；沒命中回 null。 */
function inboxFilterMatch(string $text, array $keywords): ?string {
    $haystack = mb_strtolower(mb_convert_kana($text, 'as'));
    foreach ($keywords as $keyword) {
        if ($keyword !== '' && str_contains($haystack, mb_strtolower($keyword))) return $keyword;
    }
    return null;
}

/** 全形轉半形、去頭尾空白、小寫。 */
function inboxFilterNormalize(string $text): string {
    return trim(mb_strtolower(mb_convert_kana($text, 'as')));
}

/**
 * 像訂單的訊號；有就回傳原因（給測試與除錯看），沒有回 null。
 * $lines 是擷取結果（sku_id／quantity）；$productNames 是主檔商品名稱。
 */
function inboxFilterOrderSignal(string $text, array $lines, array $productNames = []): ?string {
    foreach ($lines as $line) {
        if (!empty($line['sku_id'])) return 'product';
        if (isset($line['quantity']) && $line['quantity'] !== '' && (float)$line['quantity'] > 0) return 'quantity';
    }
    $plain = inboxFilterNormalize($text);
    if ($plain === '') return null;
    foreach ($productNames as $name) {
        $name = inboxFilterNormalize(preg_replace('~[（(].*$~u', '', (string)$name) ?? '');
        if ($name !== '' && str_contains($plain, $name)) return 'product_name';
    }
    $number = '(?:\\d+(?:\\.\\d+)?|[一二兩三四五六七八九十百半]+)';
    $unit = '(?:箱|袋|包|台斤|公斤|斤|kg|公克|克|g|顆|把|盒|件|籃|簍|份|束|條|粒|瓶|罐|串|片|朵)';
    if (preg_match('~' . $number . '\\s*' . $unit . '~u', $plain)) return 'quantity_text';
    if (preg_match('~\\d{1,2}\\s*[/／月.-]\\s*\\d{1,2}|\\d{1,2}\\s*[號日]|今天|明天|後天|大後天|下週|下周|下禮拜|禮拜[一二三四五六日天]|星期[一二三四五六日天]|週[一二三四五六日]|周[一二三四五六日]~u', $plain)) return 'date';
    if (preg_match('~改|取消|不要了|不用了|追加|加訂|加購|多加|再加|再來|再訂|補送|補貨|退貨|延後|提前|換成|減少|少一|多一|照舊|同上|跟上次|一樣的~u', $plain)) return 'change';
    if (preg_match('~下單|下訂|我要訂|想訂|要訂|預訂|訂貨|叫貨|進貨|訂購表單~u', $plain)) return 'order_intent';
    return null;
}

/** 整則訊息只有店名或客戶代碼（加好友後回覆綁定用）。 */
function inboxFilterIsBindingReply(string $text, array $customers): bool {
    $plain = preg_replace('~[\\s「」『』"\'：:，,。.!！～、]+~u', '', inboxFilterNormalize($text)) ?? '';
    if ($plain === '') return false;
    if (preg_match('~^c\\d{2,3}$~', $plain)) return true;
    foreach ($customers as $customer) {
        $id = mb_strtolower((string)($customer['customer_id'] ?? ''));
        $name = inboxFilterNormalize(preg_replace('~[（(]虛構[）)]~u', '', (string)($customer['display_name'] ?? '')) ?? '');
        if ($plain === $id || $plain === $name) return true;
        // 只回店名開頭兩字以上（青禾、稻香食堂…）或店名＋代碼
        if ($name !== '' && mb_strlen($plain) >= 2 && (str_starts_with($name, $plain) || $plain === $name . $id || $plain === $id . $name)) return true;
    }
    return false;
}

/**
 * 從來源清單拿掉要過濾的，回傳 [留下的, 被過濾的]。
 * $context：customers（customer_id, display_name）、products（name）讓判斷更準；沒給也能用。
 */
function inboxFilterSplit(array $sources, string $channel, array $keywords, array $kept, array $orderIds, array $context = []): array {
    $productNames = array_values(array_filter(array_map(fn($p) => is_array($p) ? ($p['name'] ?? '') : (string)$p,
        $context['products'] ?? [])));
    $customers = $context['customers'] ?? [];
    $keep = [];
    $filtered = [];
    foreach ($sources as $source) {
        $id = $source['source_id'];
        $text = (string)($source['raw_text'] ?? '');
        $lines = $source['lines'] ?? [];
        if (!empty($source['sku'])) $lines[] = ['sku_id' => $source['sku'], 'quantity' => $source['quantity'] ?? null];
        $rule = null;
        $keyword = null;
        if (!isset($orderIds[$id]) && !isset($kept[$id]) && empty($source['unsent_at'])
            && inboxFilterOrderSignal($text, $lines, $productNames) === null) {
            $keyword = inboxFilterMatch($text, $keywords);
            $rule = $keyword !== null ? 'keyword' : (inboxFilterIsBindingReply($text, $customers) ? 'binding_reply' : 'no_order');
        }
        // 剛被問規格的客戶回「大箱」「5公斤」「2」：留下來併進原本那張草稿
        if ($rule !== null && !isset($kept[$id]) && !empty($context['awaiting_spec'][$source['sender_code'] ?? ''])
            && function_exists('voiceSpecReply') && voiceSpecReply($text) !== null) $rule = null;
        if ($rule === null) {
            $keep[] = $source;
        } else {
            $filtered[] = ['source_id' => $id, 'channel' => $channel, 'via' => $source['via'] ?? null,
                'sender_code' => $source['sender_code'] ?? null, 'raw_text' => $source['raw_text'],
                'received_at' => $source['received_at'], 'rule' => $rule,
                'keyword' => $keyword ?? INBOX_FILTER_RULE_LABELS[$rule]];
        }
    }
    return [$keep, $filtered];
}

/** 工作台改關鍵字：逗號、頓號、空白、換行分隔；每個 1–20 字，最多 50 個。 */
function inboxFilterSaveKeywords(PDO $db, mixed $raw): void {
    if (!is_string($raw)) throw new DomainException('關鍵字格式不正確。');
    $words = array_values(array_unique(array_filter(array_map('trim',
        preg_split('/[,，、;；\s]+/u', $raw) ?: []), fn($w) => $w !== '')));
    if (count($words) > 50) throw new DomainException('關鍵字最多 50 個。');
    foreach ($words as $word) {
        if (mb_strlen($word) > 20) throw new DomainException('關鍵字「' . mb_substr($word, 0, 20) . '…」太長，每個最多 20 字。');
    }
    $db->exec("DELETE FROM inbox_filter_keywords");
    $insert = $db->prepare("INSERT INTO inbox_filter_keywords (keyword) VALUES (?)");
    foreach ($words as $word) $insert->execute([$word]);
}
