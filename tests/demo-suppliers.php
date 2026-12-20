<?php
declare(strict_types=1);
// migrations/018 虛構供應商：帳務表不存在時不動作；存在時寫入 SUP-01～06、不覆蓋既有、可重跑；
// 範例標籤（shipping.js shippingSamples.supplier）印的供應商編號都要有。在 web 容器內執行。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/schema-migrations.php';

function ds(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function dsRun(PDO $db, string $sql): void {
    foreach (schemaMigrationStatements($sql) as $s) { $q = $db->query($s); if ($q) $q->closeCursor(); }
}
function dsTable(PDO $db): bool {
    return (bool)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'acc_suppliers'")->fetchColumn();
}

$db = connectFarmDatabase();
$sql = str_replace("\r\n", "\n", (string)file_get_contents('/migrations/018-demo-suppliers.sql'));
$existed = dsTable($db);
ds(!$existed, '測試庫沒有帳務表（acc_suppliers）');
dsRun($db, $sql);
ds(!dsTable($db), '018：帳務表不存在時不報錯、也不建表');

// 與 migrations/accounting/001 相同的表結構
$db->exec("CREATE TABLE acc_suppliers (
    supplier_id VARCHAR(24) PRIMARY KEY, display_name VARCHAR(80) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE, is_simulated BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
try {
    $db->exec("INSERT INTO acc_suppliers VALUES ('SUP-03', '既有供應商名稱', FALSE, FALSE), ('ACC-DEMO-S01', '青禾合作農場（模擬）', TRUE, TRUE)");
    dsRun($db, $sql);
    $rows = $db->query("SELECT supplier_id, display_name FROM acc_suppliers ORDER BY supplier_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    ds(count($rows) === 7, '018：補上 SUP-01～06（共 7 筆含既有 ACC-DEMO-S01）');
    ds($rows['SUP-01'] === '晨田農產（虛構）', 'SUP-01 名稱沿用模擬資料集（晨田農產）');
    ds($rows['SUP-03'] === '既有供應商名稱', '已有的 SUP-03 不覆蓋');
    ds((int)$db->query("SELECT active FROM acc_suppliers WHERE supplier_id = 'SUP-03'")->fetchColumn() === 0, '已有的 SUP-03 停用狀態不動');
    foreach (['SUP-02','SUP-04','SUP-05','SUP-06'] as $id) ds(str_ends_with($rows[$id], '（虛構）'), "$id 名稱標明虛構");
    $before = $db->query("SELECT * FROM acc_suppliers ORDER BY supplier_id")->fetchAll();
    dsRun($db, $sql);
    ds($db->query("SELECT * FROM acc_suppliers ORDER BY supplier_id")->fetchAll() === $before, '018：重跑 0 變更');

    $js = (string)file_get_contents('/srv/workbench/public/shipping.js');
    preg_match_all('/"?supplier"?\s*:\s*"([A-Z0-9-]+)"/', $js, $m);
    $labels = array_unique($m[1]);
    ds(count($m[1]) === 34, '範例標籤有 34 張印供應商（label-5kg、label-3kg、label-sku-017～048）');
    ds(!array_diff($labels, array_keys($rows)), '範例標籤印的供應商編號都存在：' . implode(',', $labels));
} finally {
    $db->exec('DROP TABLE IF EXISTS acc_suppliers');
}
ds(!dsTable($db), '測試結束移除臨時 acc_suppliers');
