<?php
declare(strict_types=1);
// 交易售價預設用價目表（yy 2026-12-20 17:18）：確認人／原因可不填、只有改價才要原因、
// 批次補鎖已預留無快照訂單（可重跑）、出貨前自動鎖、migrations/019 模擬進價（售價×0.6 四捨五入、可重跑、不覆蓋）。
// 測試內暫時套帳務 migrations，結束時移除帳務表（後面的測試不受影響）。在 web 容器內執行。
putenv('OO_FARM_ACCOUNTING_ENABLED=1');
putenv('OO_FARM_ACCOUNTING_SCHEMA=oo_farm_demo');
putenv('OO_FARM_DEMO_MODE=1');
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/schema-migrations.php';
require_once '/srv/workbench/lib/accounting.php';
require_once '/srv/workbench/lib/accounting-migrations.php';

function dp(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function dpThrows(callable $fn, string $needle): bool {
    try { $fn(); } catch (DomainException $e) { return str_contains($e->getMessage(), $needle); }
    return false;
}
function dpRun(PDO $db, string $file): void {
    foreach (schemaMigrationStatements(str_replace("\r\n", "\n", (string)file_get_contents($file))) as $s) {
        $q = $db->query($s); if ($q) $q->closeCursor();
    }
}
function dpLatest(PDO $db, string $order): array {
    $set = accountingLatest($db, $order);
    $q = $db->prepare('SELECT sku_id,basis,unit_price,estimated_amount FROM acc_order_price_lines WHERE price_set_id=? ORDER BY line_no');
    $q->execute([$set['price_set_id']]);
    return [$set, $q->fetchAll()];
}
function dpTx(PDO $db, callable $fn) {
    $db->beginTransaction();
    try { $r = $fn(); $db->commit(); return $r; } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

$db = connectFarmDatabase();
$cleanup = static function () use ($db): void {
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($db->query("SELECT table_name,table_type FROM information_schema.tables WHERE table_schema=DATABASE()
        AND (LEFT(table_name,4)='acc_')")->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
        $db->exec(($type === 'VIEW' ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ') . "`$name`");
    }
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
};

// --- 019 模擬進價 ---
dpRun($db, '/migrations/019-simulated-purchase-prices.sql');
$priced = (int)$db->query('SELECT COUNT(*) FROM products WHERE unit_price > 0')->fetchColumn();
$rows = $db->query('SELECT sku_id,basis,unit_price FROM product_purchase_prices')->fetchAll(PDO::FETCH_UNIQUE);
dp($priced > 0 && count($rows) === $priced, "019：有售價的 $priced 個商品都有模擬進價");
$bad = $db->query("SELECT COUNT(*) FROM product_purchase_prices pp JOIN products p USING(sku_id)
    WHERE pp.unit_price <> GREATEST(1, ROUND(p.unit_price * 0.6, 0))")->fetchColumn();
dp((int)$bad === 0, '019：模擬進價＝售價×0.6 四捨五入到整數元');
$kg = $db->query("SELECT COUNT(*) FROM product_purchase_prices pp JOIN products p USING(sku_id)
    WHERE (pp.basis='kg') <> (NOT (p.conversion_mode='fixed' AND p.source_unit IN ('箱','袋')))")->fetchColumn();
dp((int)$kg === 0, '019：計價單位同售價（箱／袋按包裝、實秤與散裝按公斤）');
$first = array_key_first($rows);
$db->prepare('UPDATE product_purchase_prices SET unit_price=12.5 WHERE sku_id=?')->execute([$first]);
$before = $db->query('SELECT sku_id,basis,unit_price FROM product_purchase_prices ORDER BY sku_id')->fetchAll();
dpRun($db, '/migrations/019-simulated-purchase-prices.sql');
dp($db->query('SELECT sku_id,basis,unit_price FROM product_purchase_prices ORDER BY sku_id')->fetchAll() === $before,
    '019：重跑 0 變更、手動改過的模擬進價不覆蓋');
$db->prepare('UPDATE product_purchase_prices SET unit_price=GREATEST(1,ROUND((SELECT unit_price FROM products p WHERE p.sku_id=product_purchase_prices.sku_id)*0.6,0)) WHERE sku_id=?')->execute([$first]);

// --- 套帳務表＋價目表 ---
$cleanup();
try {
    accountingMigrate($db, 'oo_farm_demo', accountingMigrationFiles('/'));
    // 測試庫部分商品沒售價：暫時補 100 元，結束還原成 NULL
    $unpricedSkus = $db->query('SELECT sku_id FROM products WHERE unit_price IS NULL')->fetchAll(PDO::FETCH_COLUMN);
    $db->exec('UPDATE products SET unit_price=100 WHERE unit_price IS NULL');
    $ins = $db->prepare("INSERT INTO acc_product_prices (sku_id,basis,unit_price,effective_from,operator_label,is_simulated)
        VALUES (?,?,?,UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE,'測試價目表',TRUE)");
    foreach ($db->query('SELECT sku_id,source_unit,conversion_mode,unit_price FROM products WHERE unit_price > 0')->fetchAll() as $p) {
        $ins->execute([$p['sku_id'], accountingBases($p)[0], $p['unit_price']]);
    }
    dp(accountingEnabled($db), '測試庫帳務表就緒（accountingCheckSchema 通過）');
    $state = accountingState($db);
    dp(count($state['purchase_prices']) === $priced && $state['default_operator'] === '價目表預設', 'accountingState 帶 purchase_prices 與預設確認人');

    // 準備 3 張已預留、無快照的單（取有完整售價的 pending 單）
    $candidates = $db->query("SELECT o.order_id FROM orders o WHERE o.status='pending'
        AND NOT EXISTS (SELECT 1 FROM order_lines l JOIN products p USING(sku_id) WHERE l.order_id=o.order_id AND NOT COALESCE(p.unit_price,0) > 0)
        AND EXISTS (SELECT 1 FROM order_lines l WHERE l.order_id=o.order_id) ORDER BY o.order_id LIMIT 4")->fetchAll(PDO::FETCH_COLUMN);
    dp(count($candidates) === 4, '找到 4 張可測的訂單');
    [$a, $b, $c, $d] = $candidates;
    $db->exec("UPDATE orders SET status='reserved' WHERE order_id IN ('$a','$b','$c','$d')");
    $reservedNoSnap = (int)$db->query("SELECT COUNT(*) FROM orders o WHERE status='reserved'
        AND NOT EXISTS (SELECT 1 FROM acc_order_price_sets s WHERE s.order_id=o.order_id)")->fetchColumn();

    // 1. 確認並預留不帶 pricing（null）→ 依價目表鎖、確認人「價目表預設」
    dpTx($db, fn() => accountingLockPrices($db, $a, null, true));
    [$set, $lines] = dpLatest($db, $a);
    $defaults = accountingPrices($db);
    dp($set['operator_label'] === '價目表預設' && $set['change_reason'] === null, 'pricing 沒帶：確認人記「價目表預設」、新預留不用原因');
    dp(!array_filter($lines, fn($l) => $l['unit_price'] !== $defaults[$l['sku_id']]['unit_price']), '鎖定單價＝價目表生效價');

    // 2. 前端帶價目表價、確認人空白、單價寫 "90"（不帶小數）→ 不卡
    $order = accountingOrder($db, $b);
    $plain = fn(string $v) => rtrim(rtrim($v, '0'), '.');
    $input = ['expected_revision'=>0,'operator'=>'','reason'=>'','lines'=>array_map(fn($l) => ['sku_id'=>$l['sku_id'],
        'basis'=>$defaults[$l['sku_id']]['basis'],'unit_price'=>$plain($defaults[$l['sku_id']]['unit_price']),
        'default_price_id'=>$defaults[$l['sku_id']]['price_id']], $order['lines'])];
    dpTx($db, fn() => accountingLockPrices($db, $b, $input, true));
    dp(accountingLatest($db, $b)['operator_label'] === '價目表預設', '確認人空白、單價照價目表（整數寫法）：預留不卡');

    // 3. 改價沒原因 → 擋；有原因 → 版本 2、記操作人
    $edited = $input;
    $edited['lines'][0]['unit_price'] = '1.5';
    $edited['expected_revision'] = 1;
    dp(dpThrows(fn() => dpTx($db, fn() => accountingLockPrices($db, $b, $edited)), '調價原因'), '改價沒填原因：擋下並提示「調價原因」');
    $edited['reason'] = '老客戶折扣';
    $edited['operator'] = '小明';
    dpTx($db, fn() => accountingLockPrices($db, $b, $edited));
    [$set] = dpLatest($db, $b);
    dp((int)$set['revision_no'] === 2 && $set['operator_label'] === '小明' && $set['change_reason'] === '老客戶折扣', '改價＋原因：版本 2、記確認人與原因');

    // 4. 更新預留沿用前次改過的價（和價目表不同、和前一版相同）→ 不用原因
    $keep = $edited;
    $keep['reason'] = ''; $keep['operator'] = ''; $keep['expected_revision'] = 2;
    dpTx($db, fn() => accountingLockPrices($db, $b, $keep, true));
    [$set] = dpLatest($db, $b);
    dp((int)$set['revision_no'] === 3 && str_contains((string)$set['change_reason'], '未改價'), '更新預留沿用前次確認價：不用填原因、自動記「未改價」');

    // 5. 行數對不上／單價空白 → 該行用價目表
    $loose = ['lines'=>[['sku_id'=>$order['lines'][0]['sku_id'],'unit_price'=>'']]];
    dpTx($db, fn() => accountingLockPrices($db, $c, $loose, true));
    [, $lines] = dpLatest($db, $c);
    dp(!array_filter($lines, fn($l) => $l['unit_price'] !== $defaults[$l['sku_id']]['unit_price']), '前端明細不齊、單價空白：用價目表補');
    $cLines = accountingOrder($db, $c)['lines'];
    dp(count($lines) === count($cLines), '鎖定明細行數＝訂單行數');

    // 6. 批次補鎖：dry-run 不寫、apply 寫、重跑 0
    $dry = dpTx($db, fn() => accountingBackfillDefaultPrices($db, false));
    $expect = $reservedNoSnap - 3;
    dp(count($dry['orders']) + count($dry['skipped']) === $expect && in_array($d, array_column($dry['orders'], 'order_id'), true), "補鎖 dry-run 列出 $expect 筆（含測試單）");
    dp(accountingLatest($db, $d) === false, 'dry-run 不寫入');
    $applied = dpTx($db, fn() => accountingBackfillDefaultPrices($db, true));
    [$set, $lines] = dpLatest($db, $d);
    dp($set['operator_label'] === '價目表預設（批次補登）' && str_contains((string)$set['change_reason'], '批次補登'), '補鎖：確認人「價目表預設（批次補登）」');
    $sum = array_sum(array_map(fn($o) => (float)$o['amount'], $applied['orders']));
    dp(abs($sum - (float)$applied['total']) < 0.005, '補鎖金額合計正確 ' . $applied['total']);
    $again = dpTx($db, fn() => accountingBackfillDefaultPrices($db, true));
    dp(count($again['orders']) === 0, '補鎖重跑 0 筆');
    dp((int)$db->query('SELECT COUNT(*) FROM acc_documents')->fetchColumn() === 0, '補鎖不產生應收／應付');

    // 7. 出貨前自動鎖：已有快照不動；沒有就鎖
    dp(dpTx($db, fn() => accountingEnsureDefaultPrices($db, $d, '價目表預設（出貨自動）', 'x')) === false, '出貨自動鎖：已有快照不動');
    $db->prepare('DELETE l FROM acc_order_price_lines l JOIN acc_order_price_sets s USING(price_set_id) WHERE s.order_id=?')->execute([$d]);
    $db->prepare('DELETE FROM acc_order_price_sets WHERE order_id=?')->execute([$d]);
    dp(dpTx($db, fn() => accountingEnsureDefaultPrices($db, $d, '價目表預設（出貨自動）', '出貨時尚無價格快照')) === true
        && accountingLatest($db, $d)['operator_label'] === '價目表預設（出貨自動）', '出貨自動鎖：沒有快照就依價目表鎖');

    // 8. 前端
    $js = (string)file_get_contents('/srv/workbench/public/accounting.js');
    dp(str_contains($js, 'purchase_prices') && str_contains($js, '價格確認人（選填）') && str_contains($js, '只有改價時必填'), 'accounting.js：模擬進價自動帶入、確認人選填、原因只在改價時必填');
} finally {
    $db->exec("UPDATE orders SET status='pending' WHERE order_id IN ('" . implode("','", $candidates ?? []) . "')");
    if (!empty($unpricedSkus)) $db->exec("UPDATE products SET unit_price=NULL WHERE sku_id IN ('" . implode("','", $unpricedSkus) . "')");
    $cleanup();
}
dp((int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND LEFT(table_name,4)='acc_'")->fetchColumn() === 0, '測試結束移除臨時帳務表');
