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
