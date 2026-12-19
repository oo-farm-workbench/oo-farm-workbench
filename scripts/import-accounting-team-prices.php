<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../f-group-mysql/public/workbench-bootstrap.php';
require_once __DIR__ . '/../f-group-mysql/lib/accounting.php';

$db = null;
try {
    $manifest = json_decode(file_get_contents(__DIR__ . '/../datasets/accounting-demo/team-prices.json'),
        true, 32, JSON_THROW_ON_ERROR);
    // Bypass HTTP environment overrides only through the normal CLI deployment configuration.
    $db = connectFarmDatabase();
    if (!accountingEnabled($db)) throw new DomainException('Only the accounting database or its isolated test restore is allowed.');
    $source = 'team-demo:' . $manifest['blob'];
    if (!preg_match('/^team-demo:[0-9a-f]{40}$/D', $source)) throw new DomainException('Invalid source identifier.');
    $rows = array_column($manifest['prices'], null, 'sku_id');
    if (count($manifest['prices']) !== count($rows)) throw new DomainException('Duplicate source SKU.');

    $db->beginTransaction();
    lockWorkbenchInventory($db);
    $products = $db->query('SELECT sku_id,name,category,specification,source_unit,conversion_mode,kg_per_unit
        FROM products ORDER BY sku_id FOR UPDATE')->fetchAll();
    if (count($rows) !== 48 || count($products) !== count($rows)) {
        throw new DomainException('The source must cover all 48 catalog SKUs.');
    }
    $defaults = accountingPrices($db);
    $check = $db->prepare('SELECT basis,unit_price FROM acc_product_prices WHERE sku_id=? AND source_ref=?');
    $insert = $db->prepare("INSERT INTO acc_product_prices
        (sku_id,basis,unit_price,effective_from,operator_label,is_simulated,source_ref)
        VALUES (?,?,?,?,'ACC-3E team catalog import',TRUE,?)");
    $effective = $db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    $changes = [];
    foreach ($products as $product) {
        $sku = $product['sku_id'];
        $row = $rows[$sku] ?? null;
        if (!$row) throw new DomainException("Missing SKU $sku.");
        foreach (['name','category','specification','source_unit','conversion_mode'] as $field) {
            if ($row[$field] !== $product[$field]) throw new DomainException("$sku catalog mismatch: $field.");
        }
        $normalizeWeight = static function (?string $value): ?string {
            return $value === null ? null : rtrim(rtrim(str_contains($value,'.') ? $value : $value . '.000','0'),'.');
        };
        if ($normalizeWeight($row['kg_per_unit']) !== $normalizeWeight($product['kg_per_unit'])
            || !in_array($row['basis'],accountingBases($product),true)) {
            throw new DomainException("$sku weight or billing basis mismatch.");
        }
        $price = accountingPrice($row['unit_price']);
        $check->execute([$sku,$source]);
        $existing = $check->fetch();
        if ($existing && ($existing['basis'] !== $row['basis'] || $existing['unit_price'] !== $price)) {
            throw new DomainException("$sku has a conflicting version for the same source.");
        }
        if (!$existing) $insert->execute([$sku,$row['basis'],$price,$effective,$source]);
        $changes[] = ['sku'=>$sku,'name'=>$product['name'],'spec'=>$product['specification'],
            'previous'=>$defaults[$sku]['unit_price'] ?? null,'previous_basis'=>$defaults[$sku]['basis'] ?? null,
            'imported'=>$price,'basis'=>$row['basis'],'inserted'=>!$existing];
    }
    $db->commit();
    echo json_encode(['source'=>$source,'checked'=>count($products),'changes'=>$changes],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $error) {
    if ($db?->inTransaction()) $db->rollBack();
    fwrite(STDERR, ($error instanceof DomainException ? $error->getMessage() : 'Price import failed.') . PHP_EOL);
    exit(1);
}
