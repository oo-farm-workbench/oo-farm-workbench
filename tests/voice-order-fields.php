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
