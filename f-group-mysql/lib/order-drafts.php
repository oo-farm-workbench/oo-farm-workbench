<?php
declare(strict_types=1);
/**
 * LINE 訂單草稿（第二階段）：
 * 1. 同一個 LINE 帳號在設定時間內（預設 30 分鐘，app_settings.draft_merge_minutes，0＝不合併）連續傳來、
 *    還沒建立訂單的訊息，合併成同一筆草稿：第一則是主來源（預留時用它建立訂單），後面的追加品項／改數量／補交期合併進來。
 *    已預留（有訂單）後再傳的訊息自成新草稿。預留時把合併的訊息記在 line_draft_members；手動「拆開」記在 line_draft_splits。
 * 2. 收到訂購訊息用 reply（免額度）回覆辨識內容（品項、規格、數量、交貨日、店名、送貨地址），辨識不到寫「待確認」，
 *    請客戶回「確認」或直接傳修正。客戶回「確認」記在 line_order_confirmations，覆核卡顯示「客戶已確認」。
 * 只合併 LINE 文字訊息（不含 LINE 語音、電話、傳真）；過濾掉的訊息（寒暄、確認回覆、選單字樣）不併入。
 */
require_once dirname(__DIR__) . '/public/voice-order-fields.php';
require_once __DIR__ . '/inbox-filter.php';
require_once __DIR__ . '/line-customer.php';
require_once __DIR__ . '/customer-master.php';

const DRAFT_MERGE_DEFAULT_MINUTES = 30;
const DRAFT_CONFIRM_HOURS = 24;

function orderDraftsReady(PDO $db, bool $create = false): bool {
    $count = (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('line_draft_members','line_draft_splits','line_order_confirmations')")->fetchColumn();
    if ($count === 3 && customerMasterReady($db)) return true;
    if (!$create) return false;
    if ($db->inTransaction()) throw new LogicException('Draft schema cannot be created inside a transaction.');
    customerMasterReady($db, true);
    $db->exec("CREATE TABLE IF NOT EXISTS line_draft_members (
        member_source VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        primary_source VARCHAR(40) CHARACTER SET ascii NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_line_draft_members_primary (primary_source)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS line_draft_splits (
        source_id VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS line_order_confirmations (
        source_id VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        sender_code CHAR(12) CHARACTER SET ascii NULL,
        confirm_message VARCHAR(40) CHARACTER SET ascii NULL,
        confirmed_at DATETIME NOT NULL
    ) ENGINE=InnoDB");
    return true;
}

function orderDraftWindow(PDO $db): int {
    $value = filter_var(appSetting($db, 'draft_merge_minutes', (string)DRAFT_MERGE_DEFAULT_MINUTES), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => 1440]]);
    return $value === false ? DRAFT_MERGE_DEFAULT_MINUTES : $value;
}

function orderDraftSaveWindow(PDO $db, mixed $minutes): void {
    $value = filter_var($minutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1440]]);
    if ($value === false) throw new DomainException('合併時間請填 0 到 1440 分鐘（0＝不合併）。');
    appSettingSave($db, 'draft_merge_minutes', (string)$value);
}

/** 合併／拆開／客戶確認的紀錄。 */
function orderDraftState(PDO $db): array {
    $state = ['members' => [], 'by_primary' => [], 'splits' => [], 'confirmations' => [], 'window' => DRAFT_MERGE_DEFAULT_MINUTES];
    if (!orderDraftsReady($db)) return $state;
    foreach ($db->query('SELECT member_source, primary_source FROM line_draft_members') as $row) {
        $state['members'][$row['member_source']] = $row['primary_source'];
        $state['by_primary'][$row['primary_source']][] = $row['member_source'];
    }
    $state['splits'] = array_flip($db->query('SELECT source_id FROM line_draft_splits')->fetchAll(PDO::FETCH_COLUMN));
    $state['confirmations'] = $db->query('SELECT source_id, confirmed_at FROM line_order_confirmations')->fetchAll(PDO::FETCH_KEY_PAIR);
    $state['window'] = orderDraftWindow($db);
    return $state;
}

/** 文字裡的「送貨地址：…」（LINE 訂購表單）。 */
function orderDraftAddress(string $text): ?string {
    if (!preg_match('/(?:送貨|配送|收貨|送達)地址\s*[:：]\s*([^\n\r]+)/u', $text, $m)) return null;
    $address = trim($m[1], " \t　：:");
    return $address === '' || mb_strlen($address) > 255 ? null : $address;
}

function orderConfirmWord(string $text): bool {
    $plain = preg_replace('/[\s!！。.～~,，、😊🙏👍]+/u', '', mb_strtolower(mb_convert_kana($text, 'as'))) ?? '';
    return (bool)preg_match('/^(?:確認|確定|確認無誤|正確|沒問題|ok|okay|好的?|對|是的?|可以|ok確認|確認ok)$/u', $plain);
}

/** 依時間順序合併各則訊息的品項：同商品後面的數量是修正（覆蓋），有追加用語才相加；只有數量的一則用來補／改唯一的品項。 */
/** 還在等客戶回覆規格的 LINE 帳號（有未建單的訊息，品項規格待選）：這些人回「大箱」「5」不要被過濾。 */
function orderDraftAwaitingSpec(array $sources, array $orderIds): array {
    $awaiting = [];
    foreach ($sources as $source) {
        if (isset($orderIds[$source['source_id']]) || empty($source['sender_code'])) continue;
        if (orderDraftOpenSpecs($source['lines'] ?? [])) $awaiting[$source['sender_code']] = true;
    }
    return $awaiting;
}

/** 合併中的品項有規格待選（候選 2 種以上）的索引。 */
function orderDraftOpenSpecs(array $lines): array {
    return array_keys(array_filter($lines, fn($m) => empty($m['sku_id']) && count($m['candidates'] ?? []) > 1));
}

/** 客戶回覆規格（voiceSpecReply）套到規格待選的品項；有套到回 true。選項號碼依詢問訊息的順序（所有待選品項接續編號）。 */
function orderDraftApplySpecReply(array &$merged, array $reply): bool {
    $open = orderDraftOpenSpecs($merged);
    if (!$open) return false;
    $set = function (int $index, array $candidate) use (&$merged): void {
        $merged[$index]['sku_id'] = $candidate['sku_id'];
        $merged[$index]['source_unit'] ??= $candidate['source_unit'] ?? null;
        unset($merged[$index]['candidates']);
    };
    if (isset($reply['size'])) {
        $done = false;
        foreach ($open as $index) {
            $sized = array_values(array_filter($merged[$index]['candidates'], fn($c) => (float)($c['kg_per_unit'] ?? 0) > 0));
            $kgs = array_map(fn($c) => (float)$c['kg_per_unit'], $sized);
            if (count($sized) !== count($merged[$index]['candidates']) || count(array_unique($kgs)) !== count($kgs)) continue;
            usort($sized, fn($a, $b) => (float)$a['kg_per_unit'] <=> (float)$b['kg_per_unit']);
            $set($index, $reply['size'] === 'large' ? end($sized) : $sized[0]);
            $done = true;
        }
        return $done;
    }
    $value = (float)($reply['kg'] ?? $reply['number']);
    $matches = [];
    foreach ($open as $index) foreach ($merged[$index]['candidates'] as $candidate) {
        if ((float)($candidate['kg_per_unit'] ?? 0) === $value) $matches[] = [$index, $candidate];
    }
    if (count($matches) === 1) { $set(...$matches[0]); return true; }
    if ($matches || !isset($reply['number'])) return false;
    $options = [];
    foreach ($open as $index) foreach ($merged[$index]['candidates'] as $candidate) $options[] = [$index, $candidate];
    if ($reply['number'] < 1 || $reply['number'] > count($options)) return false;
    $set(...$options[$reply['number'] - 1]);
    return true;
}

function orderDraftMergeLines(array $messages): array {
    $merged = [];
    foreach ($messages as $message) {
        $specReply = voiceSpecReply((string)$message['text']);
        // 有規格待選時，短短的規格回覆只拿來定規格；對不到任何規格（「10公斤」但只有 3／5 kg）也不拿去改數量
        if ($specReply && orderDraftOpenSpecs($merged)) { orderDraftApplySpecReply($merged, $specReply); continue; }
        $add = (bool)preg_match('/追加|加訂|加購|多加|再加|再來|再一|另外加|加一|也要|還要/u', (string)$message['text']);
        foreach ($message['lines'] as $line) {
            $sku = $line['sku_id'] ?? null;
            $quantity = $line['quantity'] ?? null;
            // 前面有規格還沒定的品項（「高麗菜5箱」有 3kg／5kg 兩種）：
            // 後面補「高麗菜5公斤的」或只回「5公斤」→ 定下規格；後面又寫「高麗菜4箱」→ 同一項改數量。
            $open = orderDraftOpenSpecs($merged);
            $target = null;
            foreach ($open as $index) {
                $skus = array_column($merged[$index]['candidates'], 'sku_id');
                if (($sku && in_array($sku, $skus, true)) || (!$sku && !empty($line['name']) && $line['name'] === ($merged[$index]['name'] ?? null))) {
                    $target = $index;
                    break;
                }
            }
            // 「高麗菜改3箱」沒寫規格，但前面已經定了高麗菜 5 kg／箱 → 改那一項
            if ($target === null && !$sku && !empty($line['candidates'])) {
                $skus = array_column($line['candidates'], 'sku_id');
                $hits = array_keys(array_filter($merged, fn($m) => !empty($m['sku_id']) && in_array($m['sku_id'], $skus, true)));
                if (count($hits) === 1) $target = $hits[0];
            }
            if ($target === null && !$sku && empty($line['name']) && count($open) === 1 && ($line['source_unit'] ?? null) === '公斤' && $quantity !== null) {
                $bySize = array_values(array_filter($merged[$open[0]]['candidates'], fn($c) => (float)($c['kg_per_unit'] ?? 0) === (float)$quantity));
                if (count($bySize) === 1) {
                    $merged[$open[0]]['sku_id'] = $bySize[0]['sku_id'];
                    unset($merged[$open[0]]['candidates']);
                    continue;
                }
            }
            if ($target !== null) {
                $existing = &$merged[$target];
                if ($sku) { $existing['sku_id'] = $sku; unset($existing['candidates']); }
                if ($quantity !== null && $existing['quantity'] !== null && $add && $existing['source_unit'] === ($line['source_unit'] ?? null)) {
                    $existing['quantity'] += $quantity;
                } elseif ($quantity !== null) {
                    $existing['quantity'] = $quantity;
                    $existing['source_unit'] = $line['source_unit'] ?? $existing['source_unit'];
                    $existing['weight_kg'] = $line['weight_kg'] ?? $existing['weight_kg'];
                }
                unset($existing);
                continue;
            }
            if ($sku) {
                foreach ($merged as &$existing) {
                    if (($existing['sku_id'] ?? null) !== $sku) continue;
                    if ($quantity !== null && $existing['quantity'] !== null && $add) {
                        $existing['quantity'] += $quantity;
                        if ($existing['weight_kg'] !== null && ($line['weight_kg'] ?? null) !== null) $existing['weight_kg'] += $line['weight_kg'];
                    } elseif ($quantity !== null) {
                        $existing['quantity'] = $quantity;
                        $existing['source_unit'] = $line['source_unit'] ?? $existing['source_unit'];
                        $existing['weight_kg'] = $line['weight_kg'] ?? $existing['weight_kg'];
                    }
                    continue 2;
                }
                unset($existing);
                $merged[] = $line;
            } elseif ($quantity !== null && count($merged) === 1 && !$add && empty($line['name'])) {
                $merged[0]['quantity'] = $quantity;
                $merged[0]['source_unit'] = $line['source_unit'] ?? $merged[0]['source_unit'];
                if (($line['weight_kg'] ?? null) !== null) $merged[0]['weight_kg'] = $line['weight_kg'];
            } else {
                $merged[] = $line;
            }
        }
    }
    return array_values($merged);
}

/** 擷取規則沒抓到交期時的備援：「12/25」「12月25日」→ 接單日之後最近的那一天。 */
function orderDraftSimpleDate(string $text, string $receivedAt): ?string {
    if (!preg_match('~(?<!\d)(1[0-2]|0?[1-9])\s*[/／月]\s*(3[01]|[12]\d|0?[1-9])(?!\d)~u', mb_convert_kana($text, 'as'), $m)) return null;
    $received = substr($receivedAt, 0, 10);
    $year = (int)substr($received, 0, 4);
    $date = sprintf('%04d-%02d-%02d', $year, (int)$m[1], (int)$m[2]);
    if (!checkdate((int)$m[1], (int)$m[2], $year)) return null;
    if ($date < $received) $date = sprintf('%04d-%02d-%02d', $year + 1, (int)$m[1], (int)$m[2]);
    return $date;
}

/** 一組訊息合併成一筆草稿（第一則是主來源）。 */
function orderDraftCombine(array $group, array $draftState): array {
    foreach ($group as &$member) {
        if (empty($member['date'])) $member['date'] = orderDraftSimpleDate((string)$member['raw_text'], (string)$member['received_at']);
    }
    unset($member);
    $primary = $group[0];
    $confirmedAt = null;
    foreach ($group as $member) {
        $at = $draftState['confirmations'][$member['source_id']] ?? null;
        if ($at !== null && ($confirmedAt === null || $at > $confirmedAt)) $confirmedAt = $at;
    }
    $address = null;
    foreach ($group as $member) $address = orderDraftAddress((string)$member['raw_text']) ?? $address;
    $primary['delivery_address_text'] = $address;
    $primary['customer_confirmed_at'] = $confirmedAt;
    $primary['changed_after_confirm'] = $confirmedAt !== null
        && (bool)array_filter($group, fn($m) => (string)$m['received_at'] > (string)$confirmedAt);
    $multiDate = [];
    foreach ($group as $member) if (count($dates = orderDraftDatesIn((string)$member['raw_text'])) > 1) $multiDate = $dates;
    $warn = $multiDate ? '這則訊息寫了 ' . count($multiDate) . ' 個交貨日（' . implode('、', $multiDate) . '），可能是不同訂單，請分開建單。' : '';
    if (count($group) === 1) {
        if ($warn !== '') $primary['review_note'] = $warn . ($primary['review_note'] ?? '');
        $primary['multi_date'] = $multiDate;
        return $primary;
    }
    $primary['multi_date'] = $multiDate;
    $primary['merged_sources'] = array_map(fn($m) => ['source_id' => $m['source_id'], 'raw_text' => $m['raw_text'],
        'received_at' => $m['received_at']], $group);
    $primary['merged_count'] = count($group);
    $primary['raw_text'] = implode("\n", array_map(fn($m) => '［' . substr((string)$m['received_at'], 5, 11) . '］' . $m['raw_text'], $group));
    $lines = orderDraftMergeLines(array_map(fn($m) => ['text' => (string)$m['raw_text'], 'lines' => $m['lines'] ?? []], $group));
    $primary['lines'] = $lines;
    $first = $lines[0] ?? null;
    $primary['sku'] = count($lines) === 1 ? ($first['sku_id'] ?? null) : null;
    $primary['quantity'] = count($lines) === 1 ? ($first['quantity'] ?? null) : null;
    $primary['source_unit'] = count($lines) === 1 ? ($first['source_unit'] ?? null) : null;
    $primary['weight'] = count($lines) === 1 ? ($first['weight_kg'] ?? null) : null;
    foreach ($group as $member) if (!empty($member['date'])) $primary['date'] = $member['date'];
    foreach ($group as $member) {
        if (!empty($member['customer_id'])) { $primary['customer_id'] ??= $member['customer_id']; }
    }
    $notes = [];
    if (empty($primary['customer_id'])) $notes[] = '確認客戶代碼或店名';
    foreach ($lines as $i => $line) {
        $label = '第' . ($i + 1) . '項' . (!empty($line['name']) ? '（' . $line['name'] . '）' : '');
        if (isset($line['unit_guessed'])) $notes[] = $label . voiceGuessNote($line);
        if (empty($line['sku_id'])) $notes[] = $label . voiceCandidateNote($line);
        elseif (empty($line['quantity'])) $notes[] = $label . '確認數量與單位';
    }
    if (!$lines) $notes[] = '確認商品與數量';
    if (empty($primary['date'])) $notes[] = '確認交貨日期';
    $primary['review_note'] = $warn . '合併 ' . count($group) . ' 則 LINE 訊息。' . ($notes ? '待人工核對：' . implode('、', $notes) . '。' : '已合併主要欄位，請對照原文確認。');
    return $primary;
}

/** 一則訊息裡出現的不同日期（12/23、12月25日；2026/12/30 只取月日），最多列 5 個。 */
function orderDraftDatesIn(string $text): array {
    preg_match_all('~(?<![\d/／])(?:20\d\d\s*[/／年.-]\s*)?(1[0-2]|0?[1-9])\s*[/／月]\s*(3[01]|[12]\d|0?[1-9])(?!\d)~u', mb_convert_kana($text, 'as'), $m, PREG_SET_ORDER);
    $dates = [];
    foreach ($m as $hit) $dates[(int)$hit[1] . '/' . (int)$hit[2]] = true;
    return array_slice(array_keys($dates), 0, 5);
}

/** 訊息的交貨日（擷取結果，沒有時用 12/25 型式備援）。 */
function orderDraftMemberDate(array $source): ?string {
    return !empty($source['date']) ? (string)$source['date']
        : orderDraftSimpleDate((string)($source['raw_text'] ?? ''), (string)($source['received_at'] ?? ''));
}

/**
 * 連續訊息要不要另開一張卡：後一則「有品項＋有交貨日」且交貨日和目前這張卡不同 → 另一筆訂單（「12/23 高麗菜2箱」接「12/25 洋蔥1袋」）。
 * 只改交期沒有品項（「交期改12/25」）、只寫品項沒寫日期 → 照舊併進目前這張卡。
 */
function orderDraftStartsNewDate(array $group, array $source): bool {
    $date = orderDraftMemberDate($source);
    if ($date === null) return false;
    // 「改」「換成」：是在修改目前這張卡，不是另一筆
    if (preg_match('/改|換成|更正|調整|修正/u', (string)($source['raw_text'] ?? ''))) return false;
    $hasItems = (bool)array_filter($source['lines'] ?? [], fn($l) => !empty($l['sku_id']) || !empty($l['name']) || !empty($l['candidates']));
    if (!$hasItems) return false;
    $current = null;
    foreach ($group as $member) $current = orderDraftMemberDate($member) ?? $current;
    return $current !== null && $current !== $date;
}

/**
 * 待辦裡的 LINE 文字來源分組。$sources 已擷取（lines、date、customer_id）並已過濾；$orderIds 是已建立訂單的來源。
 * 回傳新的來源清單（被合併的訊息不再單獨出現）。
 */
function orderDraftGroup(array $sources, array $draftState, array $orderIds): array {
    $window = $draftState['window'] * 60;
    $bySender = [];
    $out = [];
    foreach ($sources as $source) {
        $id = $source['source_id'];
        $primary = $draftState['members'][$id] ?? null;
        if ($primary !== null && isset($orderIds[$primary])) continue;  // 已併進建好的訂單
        // 只合併 webhook 產生的 LINE 聯絡代碼（12 碼 hex）；沒有代碼的、已有訂單、已收回的各自一筆
        if (isset($orderIds[$id]) || !preg_match('/^[a-f0-9]{12}$/D', (string)($source['sender_code'] ?? ''))
            || !empty($source['unsent_at']) || $window === 0) {
            $out[] = ['at' => (string)$source['received_at'], 'group' => [$source], 'ordered' => isset($orderIds[$id])];
            continue;
        }
        $bySender[$source['sender_code']][] = $source;
    }
    foreach ($bySender as $list) {
        usort($list, fn($a, $b) => [(string)$a['received_at'], $a['source_id']] <=> [(string)$b['received_at'], $b['source_id']]);
        $group = [];
        $last = null;
        foreach ($list as $source) {
            $at = strtotime((string)$source['received_at']);
            if ($group && $at - $last <= $window && !isset($draftState['splits'][$source['source_id']])
                && !orderDraftStartsNewDate($group, $source)) {
                $group[] = $source;
            } else {
                if ($group) $out[] = ['at' => (string)$group[0]['received_at'], 'group' => $group, 'ordered' => false];
                $group = [$source];
            }
            $last = $at;
        }
        if ($group) $out[] = ['at' => (string)$group[0]['received_at'], 'group' => $group, 'ordered' => false];
    }
    $result = [];
    foreach ($out as $entry) {
        $draft = orderDraftCombine($entry['group'], $draftState);
        if ($entry['ordered'] && !empty($draftState['by_primary'][$draft['source_id']])) {
            // 已建立訂單的合併單：列出當時合併的訊息（原文由 api 補上）
            $draft['merged_member_ids'] = $draftState['by_primary'][$draft['source_id']];
        }
        $result[] = $draft;
    }
    usort($result, fn($a, $b) => [(string)$b['received_at'], $b['source_id']] <=> [(string)$a['received_at'], $a['source_id']]);
    return $result;
}

/** 給回覆訊息用的商品文字：高麗菜 5 kg／箱 × 2 箱。 */
function orderDraftLineText(array $line, array $productsBySku): string {
    $product = $productsBySku[$line['sku_id'] ?? ''] ?? null;
    $name = $product ? $product['name'] . ' ' . $product['specification'] : (($line['name'] ?? null)
        ? $line['name'] . (count($line['candidates'] ?? []) > 1 ? '（規格待選）' : '（規格待確認）') : '品項待確認');
    $unit = $product['source_unit'] ?? ($line['source_unit'] ?? '');
    $quantity = isset($line['quantity']) && $line['quantity'] !== null
        ? rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.') . ' ' . $unit : '數量待確認';
    return $name . ' × ' . $quantity;
}

/**
 * 詢問規格用的參考售價：會計模組目前生效的預設售價（acc_product_prices），沒有時用 products.unit_price。
 * 回傳 sku_id => '每箱 NT$150'。目前沒有客戶專屬價。
 */
function orderDraftPrices(PDO $db): array {
    $prices = [];
    $products = array_column($db->query('SELECT * FROM products')->fetchAll(), null, 'sku_id');
    foreach ($products as $sku => $p) {
        if (isset($p['unit_price']) && $p['unit_price'] !== null) $prices[$sku] = ['price' => (float)$p['unit_price'], 'per' => $p['source_unit']];
    }
    $hasAcc = (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'acc_product_prices'")->fetchColumn();
    if ($hasAcc) {
        foreach ($db->query("SELECT p.sku_id, p.basis, p.unit_price FROM acc_product_prices p JOIN (
                SELECT sku_id, MAX(effective_from) AS effective_from FROM acc_product_prices WHERE effective_from <= UTC_TIMESTAMP(6) GROUP BY sku_id
            ) active USING (sku_id, effective_from)") as $row) {
            $per = ['box' => '箱', 'bag' => '袋', 'kg' => 'kg'][$row['basis']] ?? null;
            if ($per !== null && isset($products[$row['sku_id']])) $prices[$row['sku_id']] = ['price' => (float)$row['unit_price'], 'per' => $per];
        }
    }
    return array_map(fn($p) => 'NT$' . rtrim(rtrim(number_format($p['price'], 2, '.', ','), '0'), '.') . '／' . $p['per'], $prices);
}

/** 規格待選的品項：一則訊息一起問，選項接續編號（客戶回號碼、公斤數或大／小都可以）。 */
function orderDraftSpecQuestion(array $lines, array $productsBySku, array $prices): string {
    $open = orderDraftOpenSpecs($lines);
    if (!$open) return '';
    $marks = ['①', '②', '③', '④', '⑤', '⑥', '⑦', '⑧', '⑨'];
    $n = 0;
    $text = "請問以下品項要哪一種規格？\n";
    foreach ($open as $index) {
        $line = $lines[$index];
        $qty = isset($line['quantity']) && $line['quantity'] !== null
            ? '，' . rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.') . ' ' . ($line['source_unit'] ?? '') : '';
        $text .= '【' . ($line['name'] ?? '品項') . $qty . "】\n";
        foreach ($line['candidates'] as $candidate) {
            $spec = $candidate['specification'] ?? ($productsBySku[$candidate['sku_id']]['specification'] ?? $candidate['sku_id']);
            $text .= ($marks[$n] ?? ($n + 1) . '.') . ' ' . $spec . (isset($prices[$candidate['sku_id']]) ? '　' . $prices[$candidate['sku_id']] : '') . "\n";
            $n++;
        }
    }
    $sample = $lines[$open[0]]['candidates'][0];
    $kg = isset($sample['kg_per_unit']) && $sample['kg_per_unit'] ? rtrim(rtrim(number_format((float)$sample['kg_per_unit'], 3, '.', ''), '0'), '.') . '公斤' : null;
    return $text . '請直接回覆規格，例如「' . ($kg ?? '1') . '」' . (count($open) === 1 ? '、「大箱」' : '') . '或選項號碼「1」。價格僅供參考，以實際出貨為準。';
}

/**
 * 同一位客戶有多張草稿（不同交貨日拆開）：分筆列出各自的交貨日與品項，回「確認」一起確認。
 * $drafts 依時間先後；規格詢問只針對 $current（客戶回覆規格會併進最新那張）。
 */
function orderDraftReplyAll(array $drafts, array $current, array $productsBySku, array $customersById, ?string $defaultAddress, array $prices = []): string {
    if (count($drafts) < 2) return orderDraftReplyText($current, $productsBySku, $customersById, $defaultAddress, $prices);
    $customer = $current['customer_id'] ?? null;
    $customerText = $customer && isset($customersById[$customer])
        ? preg_replace('/[（(]虛構[）)]$/u', '', $customersById[$customer]) . '（' . $customer . '）' : '待確認';
    $text = '已收到您的訂購訊息。不同交貨日已分成 ' . count($drafts) . " 筆訂單，目前辨識內容如下：\n店名／客戶：{$customerText}\n";
    foreach (array_values($drafts) as $i => $draft) {
        $lines = $draft['lines'] ?? [];
        $address = orderReplyAddress($draft['delivery_address_text'] ?? null, $defaultAddress);
        $text .= "\n【第 " . ($i + 1) . ' 筆】交貨日：' . (!empty($draft['date']) ? $draft['date'] : '待確認') . "\n"
            . ($lines ? implode("\n", array_map(fn($l) => '・' . orderDraftLineText($l, $productsBySku), $lines)) : '・品項待確認') . "\n"
            . "送貨地址：{$address}\n";
    }
    $question = orderDraftSpecQuestion($current['lines'] ?? [], $productsBySku, $prices);
    return $text . "\n" . ($question !== '' ? $question . "\n\n確定規格後，" : '')
        . '內容正確請回覆「確認」（' . count($drafts) . ' 筆一起確認）；需要修改請直接傳修正（例如「高麗菜改3箱」「交期改12/26」）。人員核對預留後會通知您訂單編號。';
}

function orderDraftReplyText(array $draft, array $productsBySku, array $customersById, ?string $defaultAddress, array $prices = []): string {
    $customer = $draft['customer_id'] ?? null;
    $customerText = $customer && isset($customersById[$customer])
        ? preg_replace('/[（(]虛構[）)]$/u', '', $customersById[$customer]) . '（' . $customer . '）' : '待確認';
    $lines = $draft['lines'] ?? [];
    $items = $lines ? implode("\n", array_map(fn($i, $l) => ($i + 1) . '. ' . orderDraftLineText($l, $productsBySku), array_keys($lines), $lines)) : '待確認';
    $address = orderReplyAddress($draft['delivery_address_text'] ?? null, $defaultAddress);
    $merged = ($draft['merged_count'] ?? 1) > 1 ? '（已合併您剛才的 ' . $draft['merged_count'] . ' 則訊息）' : '';
    return "已收到您的訂購訊息{$merged}，目前辨識內容如下：\n"
        . "店名／客戶：{$customerText}\n品項：\n{$items}\n"
        . '交貨日：' . (!empty($draft['date']) ? $draft['date'] : '待確認') . "\n"
        . "送貨地址：{$address}\n\n"
        . (($question = orderDraftSpecQuestion($lines, $productsBySku, $prices)) !== '' ? $question . "\n\n確定規格後，內容正確請回覆「確認」；" : '')
        . ($question === '' ? "內容正確請回覆「確認」；" : '')
        . "需要修改請直接傳修正（例如「高麗菜改3箱」「交期改12/26」）。人員核對預留後會通知您訂單編號。";
}

/**
 * webhook 用：某個 LINE 帳號最近的訊息照工作台同一套規則（擷取、綁定客戶、過濾、合併）組成草稿，回傳含 $source 的那一筆。
 * 也回傳 products／customers 給回覆文字用。
 */
function orderDraftForSender(PDO $db, string $sender, string $source): ?array {
    $since = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->modify('-2 days')->format('Y-m-d H:i:s');
    $dismiss = (bool)$db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'line_inbox' AND column_name = 'dismissed_at'")->fetchColumn();
    $q = $db->prepare("SELECT i.source_id, i.sender_code, i.raw_text, i.received_at, i.unsent_at, o.order_id
        FROM line_inbox i LEFT JOIN orders o ON o.source_id = i.source_id
        WHERE i.sender_code = ? AND i.received_at >= ? AND i.raw_text IS NOT NULL" . ($dismiss ? ' AND i.dismissed_at IS NULL' : '')
        . ' ORDER BY i.received_at, i.source_id');
    $q->execute([$sender, $since]);
    $rows = $q->fetchAll();
    if (!$rows) return null;
    $products = $db->query('SELECT sku_id, name, specification, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
    $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
    $links = lineCustomerTablesReady($db) ? array_column(lineCustomerLinkState($db)['links'], 'customer_id', 'sender_code') : [];
    $orderIds = [];
    $sources = [];
    foreach ($rows as $row) {
        if ($row['order_id']) $orderIds[$row['source_id']] = true;
        $fields = extractVoiceOrder((string)$row['raw_text'], new DateTimeImmutable(substr($row['received_at'], 0, 10)), $customers, $products);
        $item = ['source_id' => $row['source_id'], 'sender_code' => $row['sender_code'], 'raw_text' => $row['raw_text'],
            'received_at' => $row['received_at'], 'unsent_at' => $row['unsent_at'], 'customer_id' => $fields['customer_id'],
            'lines' => $fields['lines'], 'date' => $fields['delivery_date'], 'review_note' => $fields['review_note']];
        $sources[] = lineCustomerApplyLink($item, $links);
    }
    [$kept] = inboxFilterSplit($sources, 'LINE', inboxFilterKeywords($db), inboxFilterKept($db), $orderIds,
        ['customers' => $customers, 'products' => $products, 'awaiting_spec' => orderDraftAwaitingSpec($sources, $orderIds)]);
    $state = orderDraftState($db);
    $drafts = orderDraftGroup($kept, $state, $orderIds);
    // 同一位客戶還沒建單、24 小時內回覆過（或就是這一則）的其他草稿：拆成多張時回覆要一起列出
    $ack = $db->prepare('SELECT 1 FROM line_order_acknowledgements WHERE source_id = ?');
    $recent = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->modify('-' . DRAFT_CONFIRM_HOURS . ' hours')->format('Y-m-d H:i:s');
    foreach ($drafts as $draft) {
        $ids = array_column($draft['merged_sources'] ?? [['source_id' => $draft['source_id']]], 'source_id');
        if (in_array($source, $ids, true)) {
            $draft['ordered'] = isset($orderIds[$draft['source_id']]);
            $siblings = [];
            foreach (array_reverse($drafts) as $other) {
                if (isset($orderIds[$other['source_id']]) || empty($other['lines'])) continue;
                $otherIds = array_column($other['merged_sources'] ?? [['source_id' => $other['source_id']]], 'source_id');
                $isSelf = $other['source_id'] === $draft['source_id'];
                $replied = false;
                foreach ($otherIds as $otherId) { $ack->execute([$otherId]); if ($ack->fetchColumn()) { $replied = true; break; } }
                if ($isSelf || ($replied && (string)$other['received_at'] >= $recent)) $siblings[] = $other;
            }
            return ['draft' => $draft, 'siblings' => $siblings, 'products' => array_column($products, null, 'sku_id'), 'prices' => orderDraftPrices($db),
                'customers' => array_column($customers, 'display_name', 'customer_id'), 'product_names' => array_column($products, 'name')];
        }
    }
    return null;
}

/** 回覆「確認」：找這個 LINE 帳號 24 小時內最近一筆已回覆辨識內容的訊息，記成客戶已確認。回傳該來源或 null。 */
function orderDraftConfirm(PDO $db, string $sender, ?string $confirmMessage, ?string $confirmedAt = null): ?string {
    if (!orderDraftsReady($db)) return null;
    $since = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->modify('-' . DRAFT_CONFIRM_HOURS . ' hours')->format('Y-m-d H:i:s');
    // 兩張表的字元集排序規則不同（正式站 line_order_acknowledgements 是 uca1400），分開查避免 JOIN 比對錯誤
    $q = $db->prepare('SELECT source_id, received_at FROM line_inbox WHERE sender_code = ? AND received_at >= ? ORDER BY received_at DESC LIMIT 50');
    $q->execute([$sender, $since]);
    $candidates = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    // LINE 語音（轉寫後標記為訂購語音，不推播，lib/voice-order-ack.php）也可以回「確認」
    if ($db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'line_audio_jobs'")->fetchColumn()) {
        $q = $db->prepare("SELECT source_id, received_at FROM line_audio_jobs WHERE sender_code = ? AND status = 'done' AND received_at >= ? ORDER BY received_at DESC LIMIT 50");
        $q->execute([$sender, $since]);
        $candidates += $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    arsort($candidates, SORT_STRING);
    $ack = $db->prepare('SELECT 1 FROM line_order_acknowledgements WHERE source_id = ?');
    $acked = null;
    foreach (array_keys($candidates) as $candidate) {
        $ack->execute([$candidate]);
        if ($ack->fetchColumn()) { $acked = $candidate; break; }
    }
    if (!$acked) return null;
    // 確認時間＝客戶傳「確認」的時間（之後才傳的訊息算修正）
    $now = $confirmedAt ?? (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->format('Y-m-d H:i:s');
    $save = $db->prepare('INSERT INTO line_order_confirmations (source_id, sender_code, confirm_message, confirmed_at) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE confirmed_at = VALUES(confirmed_at), confirm_message = VALUES(confirm_message)');
    $save->execute([$acked, $sender, $confirmMessage, $now]);
    // 拆成多張草稿時（不同交貨日），上一則回覆一起列出的其他草稿也一起確認
    $built = orderDraftForSender($db, $sender, $acked);
    foreach ($built['siblings'] ?? [] as $other) {
        $otherIds = array_column($other['merged_sources'] ?? [['source_id' => $other['source_id']]], 'source_id');
        $last = null;
        foreach ($otherIds as $otherId) { $ack->execute([$otherId]); if ($ack->fetchColumn()) $last = $otherId; }
        if ($last !== null && $last !== $acked) $save->execute([$last, $sender, $confirmMessage, $now]);
    }
    return $acked;
}

/** 預留時：把同一筆草稿合併的其他訊息記下來（之後不再單獨出現）。驗證同一個 LINE 帳號、都還沒有訂單。 */
function orderDraftRememberMembers(PDO $db, string $primary, mixed $members): void {
    if (!is_array($members) || !$members) return;
    if (!array_is_list($members) || count($members) > 50) throw new DomainException('合併的訊息清單格式不正確，請重新讀取。');
    $sender = lineSourceSender($db, $primary);
    $check = $db->prepare('SELECT i.sender_code, o.order_id FROM line_inbox i LEFT JOIN orders o ON o.source_id = i.source_id WHERE i.source_id = ?');
    $save = $db->prepare('INSERT INTO line_draft_members (member_source, primary_source) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE primary_source = VALUES(primary_source)');
    foreach ($members as $member) {
        if (!is_string($member) || !preg_match('/^SRC-LINE-[a-f0-9]{26}$/D', $member)) throw new DomainException('合併的訊息格式不正確，請重新讀取。');
        if ($member === $primary) continue;
        $check->execute([$member]);
        $row = $check->fetch();
        if (!$row || !$sender || $row['sender_code'] !== $sender) throw new DomainException('合併的訊息不是同一位 LINE 客戶傳的，請重新讀取。');
        if ($row['order_id']) throw new DomainException('合併的訊息已經是另一筆訂單，請先拆開。');
        $save->execute([$member, $primary]);
    }
}
