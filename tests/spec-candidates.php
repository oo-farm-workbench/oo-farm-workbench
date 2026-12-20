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
expectSpec(str_contains($reply, '高麗菜（規格待確認：5 kg／箱 或 3 kg／箱） × 4 箱'), 'LINE 回覆列出可選規格');
