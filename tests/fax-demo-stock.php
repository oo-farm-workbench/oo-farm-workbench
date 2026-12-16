<?php
declare(strict_types=1);
// 在 web 容器內執行（接在 line-audio-local.sh 後段）：傳真測試單的模擬庫存是否足夠整批預留。
require_once '/srv/workbench/public/workbench-bootstrap.php';

function expectStock(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

$db = connectFarmDatabase();
$orders = json_decode((string)file_get_contents('/datasets/fax-demo/orders.json'), true, 16, JSON_THROW_ON_ERROR)['orders'];
$demand = [];
$factor = $db->prepare('SELECT kg_per_unit, specification, source_unit FROM products WHERE sku_id = ?');
foreach ($orders as $order) {
    foreach ($order['lines'] as $line) {
        $factor->execute([$line['sku_id']]);
        $product = $factor->fetch();
        expectStock($product && str_replace(' ', '', $product['specification']) === str_replace(' ', '', $line['package_spec'])
            && $product['source_unit'] === $line['unit'], $order['fixture'] . ' ' . $line['sku_id'] . ' 規格與主檔一致');
        $demand[$line['sku_id']] = ($demand[$line['sku_id']] ?? 0) + (int)round((float)$line['quantity'] * (float)$product['kg_per_unit'] * 1000);
    }
}
$available = static function () use ($db, $demand): array {
    $query = $db->query("SELECT sku_id, ROUND(available_kg * 1000) AS grams FROM inventory_availability WHERE sku_id IN ('"
        . implode("','", array_keys($demand)) . "')");
    return array_map('intval', array_column($query->fetchAll(), 'grams', 'sku_id'));
};
$short = static fn(array $stock): array => array_keys(array_filter($demand, static fn(int $grams, string $sku): bool => $grams > ($stock[$sku] ?? 0), ARRAY_FILTER_USE_BOTH));
expectStock($short($available()) !== [], '種子庫存不足以整批預留五張傳真單（' . implode('、', $short($available())) . '）');
$db->exec((string)file_get_contents('/datasets/fax-demo/stock-topup.sql'));
$after = $available();
expectStock($short($after) === [], '套用 stock-topup.sql 後五張傳真單都在可用量內');
$db->exec((string)file_get_contents('/datasets/fax-demo/stock-topup.sql'));
expectStock($available() === $after, 'stock-topup.sql 重複執行不會累加');
