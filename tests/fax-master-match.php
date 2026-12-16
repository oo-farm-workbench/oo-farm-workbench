<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/f-group-mysql/lib/fax-master-match.php';

function expectMatch(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

function sampleProduct(string $sku, string $name, string $spec, string $unit, ?string $factor, array $aliases = []): array
{
    return ['sku_id' => $sku, 'name' => $name, 'specification' => $spec, 'source_unit' => $unit,
        'conversion_mode' => $factor === null ? 'actual_weight' : 'fixed', 'kg_per_unit' => $factor, 'aliases' => $aliases];
}

function item(?string $name, ?string $spec, ?string $unit, int|float|null $qty, int|float|null $weight = null): stdClass
{
    return (object)['product_name' => $name, 'package_spec' => $spec, 'unit' => $unit, 'quantity' => $qty, 'actual_weight_kg' => $weight];
}

$customers = [
    ['customer_id' => 'C02', 'display_name' => '小滿麵攤（虛構）', 'aliases' => ['測試麵攤']],
    ['customer_id' => 'C03', 'display_name' => '小滿餐室', 'aliases' => ['測試麵攤']],
    ['customer_id' => 'C04', 'display_name' => '明日餐室', 'aliases' => ['明日小館']],
];
$products = [
    sampleProduct('SKU-A', '高麗菜', '5 kg／箱', '箱', '5.000', ['包心菜']),
    sampleProduct('SKU-B', '高麗菜', '3 kg／箱', '箱', '3.000', ['包心菜']),
    sampleProduct('SKU-D', '小白菜', '1 kg／袋', '袋', '1.000'),
    sampleProduct('SKU-E', '白蘿蔔', '變動重量箱', '箱', null),
    sampleProduct('SKU-F', '紅蘿蔔', '散裝', '公斤', '1.000'),
    sampleProduct('SKU-017', '菠菜', '6 kg／箱', '箱', '6.000'),
];
$extracted=(object)['customer_name'=>'小滿麵攤 (虛構)', 'items'=>[
    item('小白菜','1kg','袋',2),
    item('包心菜','5000公克/箱','箱',2),
    item('菠菜','1 kg／袋','袋',4),
    item('高麗菜','5 kg／箱','箱',null),
    item('紅蘿蔔','散裝','kg',1.25),
], 'issues'=>[]];
$match = faxMatchMasterData($extracted, $customers, $products);
expectMatch($match['customer']['customer']['customer_id'] === 'C02', 'normalize customer name');
expectMatch(array_column($match['lines'], 'required_weight_kg') === ['2.000','10.000',null,null,'1.250'], 'multi-item weights in document order');
expectMatch($match['lines'][1]['product']['sku_id'] === 'SKU-A', 'product alias and equivalent package grams');
expectMatch($match['lines'][2]['status'] === 'package_conflict' && $match['lines'][2]['candidates'][0]['sku_id'] === 'SKU-017',
    'keep only a suggestion on package conflict');
expectMatch($match['lines'][3]['weight_status'] === 'missing_quantity' && $match['lines'][3]['product']['sku_id'] === 'SKU-A', 'missing quantity retains SKU and leaves weight empty');
expectMatch(faxMatchCustomer((object)['customer_name'=>'未知餐室','issues'=>[]],$customers)['status']==='unknown_customer', 'unknown customer');
$prefix=faxMatchCustomer((object)['customer_name'=>'小滿','issues'=>[]],$customers);
expectMatch($prefix['customer']===null && count($prefix['candidates'])===2, 'customer prefix only suggests candidates');
expectMatch(faxMatchCustomer((object)['customer_name'=>'測試麵攤','issues'=>[]],$customers)['status']==='ambiguous_customer','shared alias requires review');
// 模糊候選：只排序給人工挑，不自動配對（傳真測試單的實際名稱）。
$seedCustomers = [
    ['customer_id' => 'C01', 'display_name' => '禾日便當（虛構）', 'aliases' => ['禾日便當']],
    ['customer_id' => 'C04', 'display_name' => '木棉食堂（虛構）', 'aliases' => ['木棉食堂']],
    ['customer_id' => 'C08', 'display_name' => '小丘餐廳（虛構）', 'aliases' => ['小丘餐廳']],
    ['customer_id' => 'C17', 'display_name' => '稻香食堂（虛構）', 'aliases' => ['稻香食堂']],
    ['customer_id' => 'C30', 'display_name' => '白露食堂（虛構）', 'aliases' => ['白露食堂']],
];
$fuzzy = faxMatchCustomer((object)['customer_name'=>'稻香便當','issues'=>[]], $seedCustomers);
expectMatch($fuzzy['status']==='unknown_customer' && $fuzzy['customer']===null
    && array_column($fuzzy['candidates'],'customer_id')===['C17'], 'shared 2-char prefix suggests 稻香食堂 without auto-match');
$fuzzy = faxMatchCustomer((object)['customer_name'=>'禾日小館','issues'=>[]], $seedCustomers);
expectMatch($fuzzy['customer']===null && ($fuzzy['candidates'][0]['customer_id'] ?? '')==='C01', '禾日小館 suggests 禾日便當');
$fuzzy = faxMatchCustomer((object)['customer_name'=>'小丘餐桌','issues'=>[]], $seedCustomers);
expectMatch($fuzzy['customer']===null && array_column($fuzzy['candidates'],'customer_id')===['C08'], 'longer shared prefix ranks 小丘餐廳');
expectMatch(faxMatchCustomer((object)['customer_name'=>'木棉食堂','issues'=>[]], $seedCustomers)['customer']['customer_id']==='C04', 'fictitious suffix alias still matches exactly');
expectMatch(faxMatchCustomer((object)['customer_name'=>'晨光早餐','issues'=>[]], $seedCustomers)['candidates']===[], 'unrelated name gets no candidates');
expectMatch(faxNameSimilarity('白露食堂', '稻香食堂') < FAX_NAME_SUGGESTION_MIN_SCORE, 'shared suffix alone is not a candidate');
$ranked = faxNameCandidates('稻香便當', [['name'=>'稻米'], ['name'=>'稻香便當餐盒'], ['name'=>'稻香食堂']], 'name');
expectMatch(array_column($ranked['suggestions'], 'name') === ['稻香便當餐盒', '稻香食堂'], 'suggestions sorted by similarity');
putenv('OO_FARM_MASTER_DATA=' . __FILE__);
expectMatch(faxMasterDataPath() === __FILE__, 'alias file path from OO_FARM_MASTER_DATA');
putenv('OO_FARM_MASTER_DATA=/nonexistent/01_master_data.json');
expectMatch(str_ends_with((string)faxMasterDataPath(), '01_master_data.json') && is_file((string)faxMasterDataPath()), 'falls back to bundled alias file');
putenv('OO_FARM_MASTER_DATA');
expectMatch(faxMatchCustomer((object)['customer_name'=>'明日小館','issues'=>[]],$customers)['customer']['customer_id']==='C04','unique customer alias');
expectMatch(faxMatchProduct(item('未知商品','1 kg/袋','袋',2),[],1,$products)['status']==='unknown_product','unknown item');
expectMatch(faxMatchProduct(item('小白菜','1 kg/袋','箱',2),[],1,$products)['status']==='unit_conflict','incompatible order unit');
expectMatch(faxMatchProduct(item('小白菜','1 kg/袋',null,2),[],1,$products)['status']==='missing_unit','missing order unit');
expectMatch(faxMatchProduct(item('高麗菜',null,'箱',2),[],1,$products)['status']==='missing_package','missing package does not choose a SKU');
expectMatch(faxMatchProduct(item('白蘿蔔','變動重量箱','箱',1),[],1,$products)['weight_status']==='missing_actual_weight','variable weight requires explicitly measured kg');
$radish=faxMatchProduct(item('白蘿蔔','變動重量箱','箱',1,5.4),[],1,$products);
expectMatch($radish['required_weight_kg']==='5.400' && $radish['actual_weight_kg']==='5.400','measured variable weight');
$conflict=faxMatchProduct(item('小白菜','1 kg/袋','袋',2,3),[],1,$products);
expectMatch($conflict['required_weight_kg']===null && $conflict['actual_weight_kg']==='3.000' &&
    $conflict['weight_status']==='actual_weight_conflict','fixed weight conflict preserves stated evidence');
expectMatch(faxMatchProduct(item('小白菜','1 kg/袋','袋',2.0001),[],1,$products)['weight_status']==='invalid_quantity','quantity precision check');
$issue=(object)['field'=>'quantity','line_number'=>1,'kind'=>'unclear'];
expectMatch(faxMatchProduct(item('小白菜','1 kg/袋','袋',2),[$issue],1,$products)['required_weight_kg']===null,
    'uncertain source quantity blocks conversion even when present');
expectMatch($extracted->items[2]->package_spec==='1 kg／袋','extracted values stay unchanged');
