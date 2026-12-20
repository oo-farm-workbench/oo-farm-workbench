<?php
declare(strict_types=1);
// 品名有多種包裝規格、訊息沒寫規格（2026-12-20 小徑焗飯「訂購表單 高麗菜5箱」＋「幫我改成4箱」）：
// 帶出品名、數量、候選規格，不自動猜規格；後續補規格要能定下來。不需資料庫。
require_once dirname(__DIR__) . '/f-group-mysql/lib/order-drafts.php';

function expectSpec(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

$customers = [['customer_id' => 'C55', 'display_name' => '小徑焗飯（虛構）']];
$products = [
    ['sku_id' => 'SKU-A', 'name' => '高麗菜', 'specification' => '5 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '5.000'],
    ['sku_id' => 'SKU-B', 'name' => '高麗菜', 'specification' => '3 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '3.000'],
    ['sku_id' => 'SKU-017', 'name' => '菠菜', 'specification' => '6 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '6.000'],
    ['sku_id' => 'SKU-X1', 'name' => '玉米筍', 'specification' => '5 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '5.000'],
    ['sku_id' => 'SKU-X2', 'name' => '玉米筍', 'specification' => '1 kg／袋', 'source_unit' => '袋', 'conversion_mode' => 'fixed', 'kg_per_unit' => '1.000'],
];
$day = new DateTimeImmutable('2026-12-20');
// 原文（店名、地址已去識別化）
$form = "📝 訂購表單\n1. 廠商／店名：小徑焗烤\n2. 訂購品項及數量：高麗菜5箱\n3. 希望到貨日期：2026/12/30\n4. 送貨地址：測試路1號";
$fields = extractVoiceOrder($form, $day, $customers, $products);
$line = $fields['lines'][0] ?? [];
expectSpec(count($fields['lines']) === 1 && $line['name'] === '高麗菜' && $line['sku_id'] === null
    && (float)$line['quantity'] === 5.0 && $line['source_unit'] === '箱', '表單「高麗菜5箱」：品名與數量 5 箱有帶出');
expectSpec(array_column($line['candidates'] ?? [], 'sku_id') === ['SKU-A', 'SKU-B'], '兩種規格都列為候選，不自動選');
expectSpec(str_contains($fields['review_note'], '選包裝規格（5 kg／箱、3 kg／箱）') && $fields['delivery_date'] === '2026-12-30',
    '核對提示列出規格、交期 2026-12-30');
expectSpec(!str_contains($fields['review_note'], '確認訂購數量與單位'), '候選規格單位都是箱：不要求再確認數量');

$one = extractVoiceOrder('我要高麗菜5公斤的4箱', $day, $customers, $products);
expectSpec(($one['lines'][0]['sku_id'] ?? null) === 'SKU-A' && empty($one['lines'][0]['candidates']), '有寫 5 公斤：直接配到 5 kg／箱，沒有候選');
$bag = extractVoiceOrder('玉米筍2袋', $day, $customers, $products);
expectSpec(($bag['lines'][0]['sku_id'] ?? null) === 'SKU-X2' && (float)$bag['lines'][0]['quantity'] === 2.0, '只有一種規格是「袋」：玉米筍2袋 → 1 kg／袋');
$multi = extractVoiceOrder('高麗菜3箱和菠菜2箱', $day, $customers, $products);
expectSpec(count($multi['lines']) === 2 && $multi['lines'][0]['sku_id'] === null && count($multi['lines'][0]['candidates']) === 2
    && $multi['lines'][1]['sku_id'] === 'SKU-017', '多品項時高麗菜也帶候選、菠菜照常配對');

// 30 分鐘內連續訊息合併
$msg = fn(string $text) => ['text' => $text, 'lines' => extractVoiceOrder($text, $day, $customers, $products)['lines']];
$merged = orderDraftMergeLines([$msg($form), $msg('那想改訂單 幫我改成4箱')]);
expectSpec(count($merged) === 1 && $merged[0]['name'] === '高麗菜' && (float)$merged[0]['quantity'] === 4.0
    && count($merged[0]['candidates']) === 2, '原文：「幫我改成4箱」→ 高麗菜改 4 箱，規格仍待選');
$merged = orderDraftMergeLines([$msg($form), $msg('高麗菜改4箱')]);
expectSpec(count($merged) === 1 && (float)$merged[0]['quantity'] === 4.0, '同品名再寫一次「高麗菜改4箱」：同一項改數量，不重複一列');
$merged = orderDraftMergeLines([$msg($form), $msg('那想改訂單 幫我改成4箱'), $msg('要5公斤的')]);
expectSpec(count($merged) === 1 && $merged[0]['sku_id'] === 'SKU-A' && (float)$merged[0]['quantity'] === 4.0 && empty($merged[0]['candidates']),
    '後面補「要5公斤的」：定成 5 kg／箱、數量維持 4 箱');
$merged = orderDraftMergeLines([$msg($form), $msg('高麗菜3公斤裝')]);
expectSpec(count($merged) === 1 && $merged[0]['sku_id'] === 'SKU-B' && (float)$merged[0]['quantity'] === 5.0, '補「高麗菜3公斤裝」：定成 3 kg／箱、數量維持 5 箱');
$merged = orderDraftMergeLines([$msg($form), $msg('再加2箱')]);
expectSpec(count($merged) === 1 || (count($merged) === 2 && $merged[0]['quantity'] == 5), '「再加2箱」不會把規格待選的那項亂改');

$draft = orderDraftCombine([
    ['source_id' => 'S1', 'raw_text' => $form, 'received_at' => '2026-12-20 14:38:44', 'customer_id' => 'C55',
        'lines' => $msg($form)['lines'], 'date' => '2026-12-30'],
    ['source_id' => 'S2', 'raw_text' => '那想改訂單 幫我改成4箱', 'received_at' => '2026-12-20 14:41:03', 'customer_id' => 'C55',
        'lines' => $msg('那想改訂單 幫我改成4箱')['lines'], 'date' => null],
], ['confirmations' => []]);
expectSpec($draft['merged_count'] === 2 && (float)$draft['quantity'] === 4.0 && $draft['date'] === '2026-12-30'
    && str_contains($draft['review_note'], '第1項（高麗菜）選包裝規格（5 kg／箱、3 kg／箱）'), '合併卡：4 箱、交期、提示要選的規格');
$reply = orderDraftReplyText($draft, array_column($products, null, 'sku_id'), ['C55' => '小徑焗飯（虛構）'], null);
expectSpec(str_contains($reply, '高麗菜（規格待選） × 4 箱'), 'LINE 回覆列出可選規格');

// ===== 只有「品名＋數量」沒寫單位；自動問規格（附價格）；客戶回規格併進同一張草稿 =====
$loose = fn(string $text) => extractVoiceOrder($text, $day, $customers, $products)['lines'];
$l = $loose('高麗菜 3');
expectSpec(count($l) === 1 && $l[0]['name'] === '高麗菜' && (float)$l[0]['quantity'] === 3.0 && $l[0]['source_unit'] === '箱'
    && $l[0]['sku_id'] === null && count($l[0]['candidates']) === 2 && $l[0]['unit_guessed'] === '', '「高麗菜 3」：品名＋3（當作箱）＋兩種候選規格');
$l = $loose('菠菜2');
expectSpec(($l[0]['sku_id'] ?? null) === 'SKU-017' && (float)$l[0]['quantity'] === 2.0 && empty($l[0]['candidates']), '「菠菜2」：主檔只有一種規格直接帶入');
$l = $loose('菠菜兩個');
expectSpec(($l[0]['sku_id'] ?? null) === 'SKU-017' && (float)$l[0]['quantity'] === 2.0 && $l[0]['unit_guessed'] === '個', '「菠菜兩個」：數量 2，標記單位是「個」待確認');
$f = extractVoiceOrder('菠菜兩個', $day, $customers, $products);
expectSpec(str_contains($f['review_note'], '訊息只寫「2個」沒寫包裝單位，先當作 2 箱'), '覆核提示說明單位是猜的');
$l = $loose('兩顆高麗菜');
expectSpec((float)($l[0]['quantity'] ?? 0) === 2.0 && count($l[0]['candidates'] ?? []) === 2, '「兩顆高麗菜」：數量在前也抓得到');
$l = $loose('高麗菜大箱 2');
expectSpec(($l[0]['sku_id'] ?? null) === 'SKU-A' && (float)$l[0]['quantity'] === 2.0, '「高麗菜大箱 2」：大箱＝公斤數最大的 5 kg／箱');
$l = $loose('高麗菜 3、菠菜2');
expectSpec(count($l) === 2 && count($l[0]['candidates']) === 2 && $l[1]['sku_id'] === 'SKU-017' && (float)$l[1]['quantity'] === 2.0, '多品項「高麗菜 3、菠菜2」');
foreach (['高麗菜 12/25' => null, '高麗菜，大學路1001號' => null] as $text => $_) {
    $l = $loose($text);
    expectSpec(($l[0]['quantity'] ?? null) === null, "「{$text}」：日期、門牌不會被當成數量");
}
expectSpec(voiceSpecReply('10公斤') === ['kg' => 10.0] && voiceSpecReply('要5kg的') === ['kg' => 5.0] && voiceSpecReply('大箱') === ['size' => 'large']
    && voiceSpecReply('都要小的') === ['size' => 'small'] && voiceSpecReply('2') === ['number' => 2] && voiceSpecReply('第一種') === ['number' => 1]
    && voiceSpecReply('那想改訂單 幫我改成4箱') === null && voiceSpecReply('4箱') === null && voiceSpecReply('確認') === null && voiceSpecReply('2個') === null,
    '客戶回覆規格的判斷（10公斤／5kg的／大箱／都要小的／2／第一種；4箱、確認不算）');

$m = fn(array $texts) => orderDraftMergeLines(array_map($msg, $texts));
$r = $m(['高麗菜 3', '大箱']);
expectSpec(count($r) === 1 && $r[0]['sku_id'] === 'SKU-A' && (float)$r[0]['quantity'] === 3.0, '回「大箱」→ 5 kg／箱，數量 3 不變');
$r = $m(['高麗菜 3', '3']);
expectSpec(count($r) === 1 && $r[0]['sku_id'] === 'SKU-B' && (float)$r[0]['quantity'] === 3.0, '回「3」：等於某個規格的公斤數 → 3 kg／箱（不是改數量）');
$r = $m(['高麗菜 3', '1']);
expectSpec($r[0]['sku_id'] === 'SKU-A' && (float)$r[0]['quantity'] === 3.0, '回「1」：選項號碼 ① 5 kg／箱');
$r = $m(['高麗菜 3', '10公斤']);
expectSpec($r[0]['sku_id'] === null && count($r) === 1 && (float)$r[0]['quantity'] === 3.0, '回「10公斤」對不到任何規格：不亂改');
// 兩個品項都缺規格：一則訊息一起問，選項接續編號
$two = array_merge($products, [['sku_id' => 'SKU-C1', 'name' => '青江菜', 'specification' => '6 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '6'],
    ['sku_id' => 'SKU-C2', 'name' => '青江菜', 'specification' => '10 kg／箱', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '10']]);
$lines = extractVoiceOrder('高麗菜 3、青江菜2', $day, $customers, $two)['lines'];
$prices = ['SKU-A' => 'NT$150／箱', 'SKU-B' => 'NT$90／箱', 'SKU-C1' => 'NT$200／箱'];
$ask = orderDraftReplyText(['customer_id' => 'C55', 'lines' => $lines, 'date' => '2026-12-30'], array_column($two, null, 'sku_id'), ['C55' => '小徑焗飯（虛構）'], null, $prices);
expectSpec(substr_count($ask, '請問以下品項要哪一種規格') === 1 && str_contains($ask, "【高麗菜，3 箱】\n① 5 kg／箱　NT$150／箱\n② 3 kg／箱　NT$90／箱")
    && str_contains($ask, "【青江菜，2 箱】\n③ 6 kg／箱　NT$200／箱\n④ 10 kg／箱\n") && str_contains($ask, '確定規格後，內容正確請回覆「確認」'), '兩個品項缺規格：同一則一起問、選項接續編號、附售價（沒定價的不寫價格）');
echo "---- 詢問規格範例 ----\n" . $ask . "\n----\n";
$r = orderDraftMergeLines([['text' => '高麗菜 3、青江菜2', 'lines' => $lines], ['text' => '4', 'lines' => []]]);
expectSpec($r[0]['sku_id'] === null && $r[1]['sku_id'] === 'SKU-C2', '兩個都缺時回「4」→ 選項 ④ 青江菜 10 kg／箱');
$r = orderDraftMergeLines([['text' => '高麗菜 3、青江菜2', 'lines' => $lines], ['text' => '都要大箱', 'lines' => []]]);
expectSpec($r[0]['sku_id'] === 'SKU-A' && $r[1]['sku_id'] === 'SKU-C2', '回「都要大箱」→ 兩項都選公斤數最大的');
$done = orderDraftReplyText(['customer_id' => 'C55', 'lines' => $m(['高麗菜 3', '大箱']), 'date' => '2026-12-30'], array_column($products, null, 'sku_id'), ['C55' => '小徑焗飯（虛構）'], null, $prices);
expectSpec(!str_contains($done, '請問以下品項') && str_contains($done, '高麗菜 5 kg／箱 × 3 箱') && str_contains($done, '內容正確請回覆「確認」'), '規格定了：回覆辨識內容＋請客戶確認');
expectSpec(orderDraftAwaitingSpec([['source_id' => 'S9', 'sender_code' => 'aaaaaaaaaaaa', 'lines' => $loose('高麗菜 3')]], []) === ['aaaaaaaaaaaa' => true]
    && orderDraftAwaitingSpec([['source_id' => 'S9', 'sender_code' => 'aaaaaaaaaaaa', 'lines' => $loose('高麗菜 3')]], ['S9' => true]) === [], '等規格回覆的帳號（已建單的不算）');
[$keep, $drop] = inboxFilterSplit([['source_id' => 'S10', 'sender_code' => 'aaaaaaaaaaaa', 'raw_text' => '大箱', 'received_at' => '2026-12-20 15:00:00'],
    ['source_id' => 'S11', 'sender_code' => 'bbbbbbbbbbbb', 'raw_text' => '大箱', 'received_at' => '2026-12-20 15:00:00']], 'LINE', [], [], [],
    ['products' => $products, 'awaiting_spec' => ['aaaaaaaaaaaa' => true]]);
expectSpec(array_column($keep, 'source_id') === ['S10'] && array_column($drop, 'source_id') === ['S11'], '等規格的客戶回「大箱」留在待辦；沒被問過的人回「大箱」照樣過濾');

// ===== 不同交貨日的連續訊息拆成兩張草稿 =====
$src = function (string $id, string $text, string $at) use ($day, $customers, $products): array {
    $f = extractVoiceOrder($text, new DateTimeImmutable(substr($at, 0, 10)), $customers, $products);
    return ['source_id' => $id, 'sender_code' => 'abcdefabcdef', 'raw_text' => $text, 'received_at' => $at, 'unsent_at' => null,
        'customer_id' => 'C55', 'lines' => $f['lines'], 'date' => $f['delivery_date'], 'review_note' => $f['review_note']];
};
$ds = ['members' => [], 'by_primary' => [], 'splits' => [], 'confirmations' => [], 'window' => 30];
$cards = orderDraftGroup([$src('S1', '12/23 高麗菜5公斤裝2箱', '2026-12-20 14:30:00'), $src('S2', '12/25 菠菜1箱', '2026-12-20 14:32:00')], $ds, []);
$byId = array_column($cards, null, 'source_id');
expectSpec(count($cards) === 2 && $byId['S1']['date'] === '2026-12-23' && $byId['S2']['date'] === '2026-12-25'
    && $byId['S1']['lines'][0]['sku_id'] === 'SKU-A' && $byId['S2']['lines'][0]['sku_id'] === 'SKU-017', '「12/23 高麗菜2箱」接「12/25 菠菜1箱」：拆成兩張、各自交期與品項');
$cards = orderDraftGroup([$src('S1', '12/23 高麗菜5公斤裝2箱', '2026-12-20 14:30:00'), $src('S2', '12/25 菠菜1箱', '2026-12-20 14:32:00'),
    $src('S3', '再加玉米筍2袋', '2026-12-20 14:33:00')], $ds, []);
$byId = array_column($cards, null, 'source_id');
expectSpec(count($cards) === 2 && $byId['S2']['merged_count'] === 2 && $byId['S2']['date'] === '2026-12-25' && count($byId['S2']['lines']) === 2,
    '後一則沒寫日期只寫品項：併進最近那張（沿用 12/25）');
$cards = orderDraftGroup([$src('S1', '12/23 高麗菜5公斤裝2箱', '2026-12-20 14:30:00'), $src('S2', '交期改12/25', '2026-12-20 14:32:00')], $ds, []);
expectSpec(count($cards) === 1 && $cards[0]['date'] === '2026-12-25', '只改交期（沒有品項）：同一張，交期改成 12/25');
$cards = orderDraftGroup([$src('S1', '12/23 高麗菜5公斤裝2箱', '2026-12-20 14:30:00'), $src('S2', '高麗菜改3箱，交期改12/26', '2026-12-20 14:32:00')], $ds, []);
expectSpec(count($cards) === 1 && $cards[0]['date'] === '2026-12-26' && (float)$cards[0]['lines'][0]['quantity'] === 3.0, '「高麗菜改3箱，交期改12/26」：有「改」是修改同一張');
$cards = orderDraftGroup([$src('S1', '12/23 高麗菜5公斤裝2箱', '2026-12-20 14:30:00'), $src('S2', '12/23 菠菜1箱', '2026-12-20 14:32:00')], $ds, []);
expectSpec(count($cards) === 1 && count($cards[0]['lines']) === 2, '同一個交貨日的兩則：照舊合併');
// 正式站那段測試（去識別化）：高麗菜表單 12/30 → 改4箱 → 高麗菜 5公斤 12/30 → 菠菜表單 12/31 → 奇異果表單 2027/1/20
$form2 = fn(string $item, string $date) => "📝 訂購表單\n1. 廠商／店名：小徑焗烤\n2. 訂購品項及數量：{$item}\n3. 希望到貨日期：{$date}\n4. 送貨地址：測試路1號";
$cards = orderDraftGroup([$src('P1', $form2('高麗菜5箱', '2026/12/30'), '2026-12-20 14:38:44'), $src('P2', '那想改訂單 幫我改成4箱', '2026-12-20 14:41:03'),
    $src('P3', $form2('高麗菜 5公斤', '2026/12/30'), '2026-12-20 14:44:57'), $src('P4', $form2('菠菜 3箱', '2026/12/31'), '2026-12-20 14:47:05')], $ds, []);
$byId = array_column($cards, null, 'source_id');
expectSpec(count($cards) === 2 && $byId['P1']['merged_count'] === 3 && $byId['P1']['date'] === '2026-12-30'
    && $byId['P1']['lines'][0]['sku_id'] === 'SKU-A' && (float)$byId['P1']['lines'][0]['quantity'] === 4.0 && count($byId['P1']['lines']) === 1
    && $byId['P4']['date'] === '2026-12-31' && $byId['P4']['lines'][0]['sku_id'] === 'SKU-017' && (float)$byId['P4']['lines'][0]['quantity'] === 3.0,
    '正式站情境：高麗菜 5kg×4 箱（12/30）一張、菠菜 3 箱（12/31）另一張');
$all = orderDraftReplyAll([$byId['P1'], $byId['P4']], $byId['P4'], array_column($products, null, 'sku_id'), ['C55' => '小徑焗飯（虛構）'], null, []);
expectSpec(str_contains($all, '分成 2 筆訂單') && str_contains($all, "【第 1 筆】交貨日：2026-12-30\n・高麗菜 5 kg／箱 × 4 箱")
    && str_contains($all, "【第 2 筆】交貨日：2026-12-31\n・菠菜 6 kg／箱 × 3 箱") && str_contains($all, '2 筆一起確認'), 'LINE 回覆：分兩筆列出交貨日＋品項，確認一起確認');
echo "---- 拆兩筆回覆範例 ----\n" . $all . "\n----\n";
$one = orderDraftGroup([$src('M1', '12/23 高麗菜5公斤裝2箱，12/25 菠菜1箱', '2026-12-20 14:30:00')], $ds, []);
expectSpec(count($one) === 1 && str_contains($one[0]['review_note'], '寫了 2 個交貨日（12/23、12/25）') && $one[0]['multi_date'] === ['12/23', '12/25'],
    '同一則寫兩個交貨日：覆核卡提示要分開建單');
