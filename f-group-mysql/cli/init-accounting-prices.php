<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
if(!is_file($root.'/public/workbench-bootstrap.php'))$root='/srv/workbench';
require_once $root.'/public/workbench-bootstrap.php';
require_once $root.'/lib/accounting.php';

function catalogUnitWeight(mixed $value): ?string
{
    if($value===null||$value==='')return null;
    $value=(string)$value;
    return str_contains($value,'.')?rtrim(rtrim($value,'0'),'.'):$value;
}

function verifiedCatalogBasis(array $product,?array $approved): ?string
{
    if($approved===null)return null;
    foreach(['sku_id','name','category','specification','source_unit','conversion_mode'] as $field){
        if($product[$field]!==($approved[$field]??null))return null;
    }
    if(catalogUnitWeight($product['kg_per_unit'])!==catalogUnitWeight($approved['kg_per_unit']??null))return null;
    $basis=$approved['basis']??null;
    return in_array($basis,accountingBases($product),true)?$basis:null;
}

$mode=$argv[1]??'';
$expected=$argv[2]??'';
if(count($argv)!==3||!in_array($mode,['dry-run','apply'],true)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$expected)){
    fwrite(STDERR,"Usage: php init-accounting-prices.php dry-run|apply <expected-demo-schema>".PHP_EOL);
    exit(2);
}
$db=null;
try{
    if(getenv('OO_FARM_DEMO_MODE')!=='1')throw new RuntimeException('Classroom demonstration mode is required.');
    $db=connectFarmDatabase();
    if($db->query('SELECT DATABASE()')->fetchColumn()!==$expected||getenv('OO_FARM_ACCOUNTING_SCHEMA')!==$expected)
        throw new RuntimeException('The selected schema and configured demonstration schema must match the explicit target.');
    accountingCheckSchema($db);
    $manifest=$root.'/datasets/accounting-demo/team-prices.json';
    if(!is_file($manifest))$manifest=dirname($root).'/datasets/accounting-demo/team-prices.json';
    if(!is_readable($manifest))throw new RuntimeException('The approved catalog basis manifest is unavailable.');
    $catalog=json_decode(file_get_contents($manifest),true,64,JSON_THROW_ON_ERROR)['prices']??[];
    $approved=array_column($catalog,null,'sku_id');
    if(!$approved||count($approved)!==count($catalog))throw new RuntimeException('The approved catalog basis manifest is invalid.');
    if($mode==='dry-run')$db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    if($mode==='apply')lockWorkbenchInventory($db);
    $lock=$mode==='apply'?' FOR UPDATE':'';
    $products=$db->query('SELECT sku_id,name,category,specification,source_unit,conversion_mode,kg_per_unit,unit_price
        FROM products ORDER BY sku_id'.$lock)->fetchAll();
    $existing=$db->prepare('SELECT price_id FROM acc_product_prices WHERE sku_id=? LIMIT 1'.$lock);
    $insert=$mode==='apply'?$db->prepare("INSERT INTO acc_product_prices
        (sku_id,basis,unit_price,effective_from,operator_label,is_simulated,source_ref)
        VALUES (?,?,?,UTC_TIMESTAMP(6),'課堂展示售價初始化',TRUE,'products-unit-price-demo-v1')"):null;
    $result=['mode'=>$mode,'planned'=>[],'inserted'=>[],'existing'=>[],'review'=>[],
        'purchase_cost_review'=>[],
        'cost_note'=>'未匯入成本。供應商、採購單價及計價基礎於進貨時人工確認。'];
    foreach($products as $product){
        $sku=$product['sku_id'];
        $result['purchase_cost_review'][]=['sku'=>$sku,'reason'=>'需依供應商及本次進貨確認採購成本與計價基礎'];
        $existing->execute([$sku]);
        if($existing->fetchColumn()!==false){
            $result['existing'][]=$sku;
            continue;
        }
        $basis=verifiedCatalogBasis($product,$approved[$sku]??null);
        $price=null;
        try{$price=accountingPrice($product['unit_price']);}catch(DomainException){}
        $issues=[];
        if($basis===null)$issues[]='SKU、包裝規格或計價基礎尚未確認';
        if($price===null)$issues[]='products.unit_price 缺價或不合法';
        if($issues){
            $result['review'][]=['sku'=>$sku,'issues'=>$issues];
            continue;
        }
        $result['planned'][]=['sku'=>$sku,'basis'=>$basis,'unit_price'=>$price];
        if($insert!==null){
            $insert->execute([$sku,$basis,$price]);
            $result['inserted'][]=$sku;
        }
    }
    if($mode==='apply')$db->commit();else $db->rollBack();
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){
    if($db?->inTransaction())$db->rollBack();
    fwrite(STDERR,($e instanceof PDOException?'Price initialization failed. SQLSTATE '.$e->getCode():$e->getMessage()).PHP_EOL);
    exit(1);
}
