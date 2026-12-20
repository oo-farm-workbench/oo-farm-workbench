<?php
declare(strict_types=1);
// 電話／LINE 語音逐字稿的客戶辨識（不需資料庫、不跑模型）。
require_once dirname(__DIR__) . '/f-group-mysql/public/voice-order-fields.php';

function expectVoice(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

$customers = [
    ['customer_id' => 'C01', 'display_name' => '禾日便當（虛構）'],
    ['customer_id' => 'C04', 'display_name' => '木棉食堂（虛構）'],
    ['customer_id' => 'C08', 'display_name' => '小丘餐廳（虛構）'],
    ['customer_id' => 'C17', 'display_name' => '稻香食堂（虛構）'],
    ['customer_id' => 'C30', 'display_name' => '白露食堂（虛構）'],
];
$products = [['sku_id' => 'SKU-A', 'name' => '高麗菜', 'specification' => '5 kg／箱', 'source_unit' => '箱',
    'conversion_mode' => 'fixed', 'kg_per_unit' => '5.000']];
$day = new DateTimeImmutable('2026-12-07');

$exact = extractVoiceOrder('你好我是木棉食堂，明天要高麗菜三箱', $day, $customers, $products);
expectVoice($exact['customer_id'] === 'C04' && $exact['customer_candidates'] === [], '完整店名直接配對');
$fuzzy = extractVoiceOrder('你好我是稻香便當，明天要高麗菜三箱', $day, $customers, $products);
expectVoice($fuzzy['customer_id'] === null && $fuzzy['customer_candidates'] === ['C17'], '店名不完全相同只給候選，不自動選');
expectVoice(str_contains($fuzzy['review_note'], '可能是：C17 稻香食堂'), '候選寫進核對提示');
$fuzzy = extractVoiceOrder('這裡是小丘餐桌，明天高麗菜兩箱', $day, $customers, $products);
expectVoice($fuzzy['customer_id'] === null && ($fuzzy['customer_candidates'][0] ?? '') === 'C08', '小丘餐桌 → 候選 C08');
$none = extractVoiceOrder('明天要高麗菜三箱', $day, $customers, $products);
expectVoice($none['customer_id'] === null && $none['customer_candidates'] === [] && !str_contains($none['review_note'], '可能是'), '沒提到店名時沒有候選');
$byId = extractVoiceOrder('客戶 C 十七，明天高麗菜三箱', $day, $customers, $products);
expectVoice($byId['customer_id'] === 'C17', '客戶代碼照舊可辨識');

// 包裝規格只寫公斤數（「一箱高麗菜3kg」「高麗菜五公斤」）也能對到規格；常見誤字。
$sizes = [
    ['sku_id' => 'SKU-A', 'name' => '高麗菜', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '5.000'],
    ['sku_id' => 'SKU-B', 'name' => '高麗菜', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '3.000'],
    ['sku_id' => 'SKU-017', 'name' => '菠菜', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '6.000'],
    ['sku_id' => 'SKU-I', 'name' => '玉米筍', 'source_unit' => '袋', 'conversion_mode' => 'fixed', 'kg_per_unit' => '1.000'],
];
$o = extractVoiceOrder('我要一箱高麗菜3kg', $day, $customers, $sizes);
expectVoice($o['sku_id'] === 'SKU-B' && (float)$o['quantity'] === 1.0 && $o['source_unit'] === '箱', '一箱高麗菜3kg → SKU-B 1 箱');
$o = extractVoiceOrder('我要一箱高麗菜三公斤。', $day, $customers, $sizes);
expectVoice($o['sku_id'] === 'SKU-B' && (float)$o['quantity'] === 1.0, '一箱高麗菜三公斤 → SKU-B 1 箱');
$o = extractVoiceOrder('高麗菜五公斤', $day, $customers, $sizes);
expectVoice($o['sku_id'] === 'SKU-A' && $o['quantity'] === null, '高麗菜五公斤 → SKU-A，數量待確認');
$o = extractVoiceOrder('三香搞理菜,五公斤。', $day, $customers, $sizes);
expectVoice($o['sku_id'] === 'SKU-A', '搞理菜誤字 → 高麗菜');
$o = extractVoiceOrder('高麗菜四公斤', $day, $customers, $sizes);
expectVoice($o['sku_id'] === null, '公斤數不是任何包裝規格時不亂配');
$o = extractVoiceOrder('我要2箱6kg的菠菜和1袋1kg玉米筍', $day, $customers, $sizes);
expectVoice($o['sku_id'] === null && str_contains($o['review_note'], '多個品項'), '多品項不自動填');

// 多品項：逐段擷取，舊欄位留空，明細在 lines。
$o = extractVoiceOrder('我要2箱6kg的菠菜和1袋1kg玉米筍', $day, $customers, $sizes);
expectVoice(count($o['lines']) === 2, '菠菜和玉米筍 → 兩個品項');
expectVoice($o['lines'][0]['sku_id'] === 'SKU-017' && (float)$o['lines'][0]['quantity'] === 2.0 && $o['lines'][0]['source_unit'] === '箱',
    '第1項：菠菜 SKU-017 2 箱');
expectVoice($o['lines'][1]['sku_id'] === 'SKU-I' && (float)$o['lines'][1]['quantity'] === 1.0 && $o['lines'][1]['source_unit'] === '袋',
    '第2項：玉米筍 SKU-I 1 袋');
expectVoice($o['quantity'] === null && $o['source_unit'] === null, '多品項時舊的單一數量欄位維持空白');
$o = extractVoiceOrder('木棉食堂，明天要菠菜兩箱、玉米筍三袋，還有高麗菜5公斤裝一箱', $day, $customers, $sizes);
expectVoice($o['customer_id'] === 'C04' && $o['delivery_date'] === '2026-12-08', '多品項共用客戶與交期');
expectVoice(array_map(fn($l) => [$l['sku_id'], (float)$l['quantity']], $o['lines'])
    === [['SKU-017', 2.0], ['SKU-I', 3.0], ['SKU-A', 1.0]], '頓號、逗號、還有切成三個品項');
$o = extractVoiceOrder("菠菜，兩箱\n玉米筍，一袋", $day, $customers, $sizes);
expectVoice(array_map(fn($l) => [$l['sku_id'], (float)$l['quantity']], $o['lines'])
    === [['SKU-017', 2.0], ['SKU-I', 1.0]], '品名和數量被逗號隔開也能對上；換行切段');
$o = extractVoiceOrder('高麗菜一箱跟菠菜一箱', $day, $customers, $sizes);
expectVoice($o['lines'][0]['sku_id'] === null && (float)$o['lines'][0]['quantity'] === 1.0 && $o['lines'][1]['sku_id'] === 'SKU-017'
    && str_contains($o['review_note'], '第1項（高麗菜）選包裝規格（')
    && count($o['lines'][0]['candidates'] ?? []) === 2, '兩種包裝規格的品項留空、列出候選並提示逐項核對');
$o = extractVoiceOrder('菠菜一箱和菠菜兩箱還有玉米筍一袋', $day, $customers, $sizes);
expectVoice(count($o['lines']) === 2 && (float)$o['lines'][0]['quantity'] === 3.0, '同一商品講兩次合併數量');
$o = extractVoiceOrder('明天要高麗菜三箱', $day, $customers, $products);
expectVoice(count($o['lines']) === 1 && $o['lines'][0]['sku_id'] === 'SKU-A' && (float)$o['lines'][0]['quantity'] === 3.0,
    '單品項的 lines 與舊欄位一致');
$fruits = [['sku_id' => 'SKU-037', 'name' => '葡萄', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '5'],
    ['sku_id' => 'SKU-040', 'name' => '葡萄柚', 'source_unit' => '箱', 'conversion_mode' => 'fixed', 'kg_per_unit' => '10']];
$o = extractVoiceOrder('葡萄柚兩箱', $day, $customers, $fruits);
expectVoice($o['sku_id'] === 'SKU-040' && count($o['lines']) === 1, '葡萄柚不會同時算成葡萄');
$o = extractVoiceOrder('葡萄柚兩箱和葡萄一箱', $day, $customers, $fruits);
expectVoice(array_column($o['lines'], 'sku_id') === ['SKU-040', 'SKU-037'], '葡萄柚和葡萄分成兩個品項');
