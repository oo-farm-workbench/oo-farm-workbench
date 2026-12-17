<?php
declare(strict_types=1);
/**
 * 接單待辦關鍵字過濾：LINE／電話來源的文字含關鍵字（例如 菜單、價目表、測試），
 * 而且擷取不到任何「商品＋數量」、也還沒建立訂單時，不顯示在待辦，改放「已過濾」區，可以放回待辦。
 * 關鍵字存在 inbox_filter_keywords；表還沒建立時用預設關鍵字。放回待辦的來源記在 inbox_filter_keep。
 */
const INBOX_FILTER_DEFAULT_KEYWORDS = ['菜單', '價目表', '價格表', '報價', '測試', 'test'];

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

/**
 * 從來源清單拿掉要過濾的，回傳 [留下的, 被過濾的]。
 * 不過濾：已建立訂單（任何狀態）、放回待辦過、擷取到商品＋數量的（可能是真的訂單）。
 */
function inboxFilterSplit(array $sources, string $channel, array $keywords, array $kept, array $orderIds): array {
    $keep = [];
    $filtered = [];
    foreach ($sources as $source) {
        $id = $source['source_id'];
        $hasOrderLine = false;
        foreach ($source['lines'] ?? [] as $line) {
            if (!empty($line['sku_id']) && !empty($line['quantity'])) $hasOrderLine = true;
        }
        $keyword = isset($orderIds[$id]) || isset($kept[$id]) || $hasOrderLine || !empty($source['unsent_at'])
            ? null : inboxFilterMatch((string)$source['raw_text'], $keywords);
        if ($keyword === null) {
            $keep[] = $source;
        } else {
            $filtered[] = ['source_id' => $id, 'channel' => $channel, 'via' => $source['via'] ?? null,
                'sender_code' => $source['sender_code'] ?? null, 'raw_text' => $source['raw_text'],
                'received_at' => $source['received_at'], 'keyword' => $keyword];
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
