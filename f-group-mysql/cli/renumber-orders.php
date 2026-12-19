<?php
declare(strict_types=1);
/**
 * 把所有訂單（含舊單）改成對外編號「客戶代碼-接單日YYMMDD-流水號」，例 C03-261217-01。可重跑（已編好的不會再改）。
 *
 *   php renumber-orders.php --dry-run            只預覽，不寫入
 *   php renumber-orders.php                      執行（先備份資料庫！）
 *   php renumber-orders.php --format=csv         輸出 舊號→新號 對照表（CSV，含全部訂單）
 *
 * 規則見 lib/order-numbers.php：日期＝orders.received_date（接單日），同客戶同日依建立時間排序；
 * 內部 order_id 不變（order_lines／shipments／傳真／帳務的外鍵不用動），新號寫 orders.order_no，
 * 舊號（內部單號、已推播的通知編號）寫 order_number_aliases，可用舊號查詢。
 */
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
if (!is_file($root . '/public/workbench-bootstrap.php')) $root = '/srv/workbench';
require_once $root . '/public/workbench-bootstrap.php';
require_once $root . '/lib/order-numbers.php';

$options = getopt('', ['dry-run', 'format:']);
$dryRun = isset($options['dry-run']);
$format = $options['format'] ?? 'json';
if (!in_array($format, ['json', 'csv', 'text'], true)) {
    fwrite(STDERR, "Usage: php renumber-orders.php [--dry-run] [--format=json|csv|text]\n");
    exit(2);
}
try {
    $db = connectFarmDatabase();
    $total = (int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    if ($dryRun && !orderNumbersReady($db)) {
        // 預覽時不改資料庫結構：在暫存連線裡先建，最後整個回滾不行（DDL 會隱含 commit），所以只用假設的空編號計算。
        fwrite(STDERR, "注意：資料庫還沒有 orders.order_no，預覽以「全部沒有編號」計算。\n");
        $changes = orderNumbersPreviewWithoutSchema($db);
    } else {
        orderNumbersReady($db, true);
        $lock = $db->query("SELECT GET_LOCK('oo-order-numbers', 30)")->fetchColumn();
        if (!$lock) throw new RuntimeException('另一個編號作業正在執行，請稍後再試。');
        try {
            $changes = orderNumbersSync($db, null, $dryRun);
        } finally {
            $db->query("SELECT RELEASE_LOCK('oo-order-numbers')");
        }
    }
    if ($format === 'csv') {
        $out = fopen('php://output', 'w');
        fputcsv($out, ['order_id', 'source_id', 'customer_id', 'received_date', 'old_no', 'new_no', 'action', 'notified_old'], ',', '"', '');
        if ($dryRun) {
            foreach ($changes as $c) fputcsv($out, [$c['order_id'], $c['source_id'], $c['customer_id'], $c['received_date'],
                $c['old_no'], $c['new_no'], $c['action'], $c['notified_old']], ',', '"', '');
        } else {
            $rows = $db->query("SELECT o.order_id, o.source_id, o.customer_id, o.received_date, o.order_no,
                (SELECT GROUP_CONCAT(a.old_no ORDER BY a.kind, a.old_no SEPARATOR ' ') FROM order_number_aliases a
                    WHERE a.order_id = o.order_id) AS old_numbers,
                (SELECT GROUP_CONCAT(a.old_no SEPARATOR ' ') FROM order_number_aliases a
                    WHERE a.order_id = o.order_id AND a.notified = 1) AS notified_old
                FROM orders o ORDER BY o.customer_id, o.received_date, o.order_no");
            foreach ($rows as $r) fputcsv($out, [$r['order_id'], $r['source_id'], $r['customer_id'], $r['received_date'],
                $r['old_numbers'], $r['order_no'], 'current', $r['notified_old']], ',', '"', '');
        }
        exit(0);
    }
    $report = ['dry_run' => $dryRun, 'orders' => $total, 'changed' => count($changes),
        'by_action' => array_count_values(array_column($changes, 'action')),
        'fallback_customer' => count(array_filter($changes, fn($c) => $c['customer_id'] === ORDER_NO_FALLBACK_CUSTOMER)),
        'notified_old_changed' => array_values(array_filter(array_map(fn($c) => $c['notified_old'] === null ? null
            : ['order_id' => $c['order_id'], 'customer_id' => $c['customer_id'], 'old' => $c['notified_old'], 'new' => $c['new_no']],
            $changes))),
        'sample' => array_slice($changes, 0, 5) + [], 'latest' => array_slice($changes, -8)];
    if (!$dryRun) {
        $report['check'] = [
            'without_number' => (int)$db->query('SELECT COUNT(*) FROM orders WHERE order_no IS NULL')->fetchColumn(),
            'duplicates' => (int)$db->query('SELECT COUNT(*) FROM (SELECT order_no FROM orders WHERE order_no IS NOT NULL
                GROUP BY order_no HAVING COUNT(*) > 1) d')->fetchColumn(),
            'bad_format' => (int)$db->query("SELECT COUNT(*) FROM orders WHERE order_no NOT REGEXP '^C[0-9]{2,}-[0-9]{6}-[0-9]{2,}$'")->fetchColumn(),
            'aliases' => (int)$db->query('SELECT COUNT(*) FROM order_number_aliases')->fetchColumn(),
            'notified_aliases' => $db->query("SELECT old_no, new_no, order_id FROM order_number_aliases WHERE notified = 1 ORDER BY old_no")->fetchAll(),
        ];
    }
    if ($format === 'text') {
        printf("%s：訂單 %d 筆，%s %d 筆。\n", $dryRun ? '預覽' : '完成', $total, $dryRun ? '將變更' : '已變更', count($changes));
        foreach ($changes as $c) printf("%s\t%s\t%s → %s\t%s\n", $c['customer_id'], $c['received_date'], $c['old_no'], $c['new_no'], $c['action']);
        exit(0);
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, '編號失敗：' . $e->getMessage() . "\n");
    exit(1);
}

/** 資料庫還沒升級時的預覽：全部視為沒有編號，序號從 1 開始（已推播的新格式編號沿用）。 */
function orderNumbersPreviewWithoutSchema(PDO $db): array {
    $notifications = orderNumbersTableExists($db, 'order_notifications')
        ? $db->query('SELECT source_id, public_number, status FROM order_notifications')->fetchAll(PDO::FETCH_UNIQUE) : [];
    $rows = $db->query('SELECT order_id, source_id, customer_id, received_date FROM orders')->fetchAll();
    $times = orderNumberCreatedTimes($db);
    foreach ($rows as &$row) $row['created'] = $times['src:' . $row['source_id']] ?? $times['ord:' . $row['order_id']] ?? '';
    unset($row);
    usort($rows, fn($a, $b) => [$a['received_date'], $a['created'], $a['order_id']] <=> [$b['received_date'], $b['created'], $b['order_id']]);
    $used = [];
    $assigned = [];
    foreach ($rows as $row) {
        $n = $notifications[$row['source_id']] ?? null;
        $customer = $row['customer_id'] ?: ORDER_NO_FALLBACK_CUSTOMER;
        if ($n && preg_match('/^' . preg_quote($customer, '/') . '-\d{6}-\d{2,}$/D', (string)$n['public_number'])) {
            $assigned[$row['order_id']] = $n['public_number'];
            $used[$n['public_number']] = true;
        }
    }
    $changes = [];
    foreach ($rows as $row) {
        $n = $notifications[$row['source_id']] ?? null;
        $customer = $row['customer_id'] ?: ORDER_NO_FALLBACK_CUSTOMER;
        $new = $assigned[$row['order_id']] ?? null;
        if ($new === null) {
            $ymd = str_replace('-', '', $row['received_date']);
            $seq = 0;
            do { $new = orderNumberFormat($customer, $ymd, ++$seq); } while (isset($used[$new]));
            $used[$new] = true;
        }
        $changes[] = ['order_id' => $row['order_id'], 'source_id' => $row['source_id'], 'customer_id' => $customer,
            'received_date' => $row['received_date'], 'created' => $row['created'],
            'old_no' => $n['public_number'] ?? $row['order_id'], 'new_no' => $new,
            'action' => isset($assigned[$row['order_id']]) ? 'adopt_notified' : 'assign',
            'notified_old' => $n && $n['status'] === 'sent' && $n['public_number'] !== $new ? $n['public_number'] : null];
    }
    return $changes;
}
