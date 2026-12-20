<?php
declare(strict_types=1);
// 已預留、還沒有價格快照的訂單依價目表（acc_product_prices 生效價）補鎖售價快照。
// 確認人記「價目表預設（批次補登）」。已有快照的單不動；可重跑（第二次 0 筆）。
// 已出貨的舊單不補、也不補應收：組員 05bf510 設計為帳務總覽「歷史展示交易」試算，不計入應收。
// 用法：php /tools/backfill-default-prices.php dry-run|apply <OO_FARM_ACCOUNTING_SCHEMA>
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
if (!is_file($root . '/public/workbench-bootstrap.php')) $root = '/srv/workbench';
require_once $root . '/public/workbench-bootstrap.php';
require_once $root . '/lib/accounting.php';

$mode = $argv[1] ?? '';
$expected = $argv[2] ?? '';
if (count($argv) !== 3 || !in_array($mode, ['dry-run', 'apply'], true) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $expected)) {
    fwrite(STDERR, "Usage: php backfill-default-prices.php dry-run|apply <accounting-schema>" . PHP_EOL);
    exit(2);
}
$db = null;
try {
    $db = connectFarmDatabase();
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
        throw new RuntimeException('Target schema mismatch.');
    }
    if (!accountingEnabled($db)) throw new RuntimeException('Accounting is disabled on this database.');
    $db->beginTransaction();
    if ($mode === 'apply') lockWorkbenchInventory($db);
    $result = accountingBackfillDefaultPrices($db, $mode === 'apply');
    if ($mode === 'apply') $db->commit(); else $db->rollBack();
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
