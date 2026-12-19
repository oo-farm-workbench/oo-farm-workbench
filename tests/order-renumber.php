<?php
declare(strict_types=1);
// 在 web 容器內執行（測試套件最後）：所有訂單改成「客戶代碼-接單日YYMMDD-流水號」。
// 模擬改號前的資料庫（沒有編號、舊格式通知已推播、新格式通知已推播），跑 cli/renumber-orders.php：
// 預覽不寫入、全部有編號且不重複、同客戶同日依建立時間、已推播的新格式沿用、舊號可查、可重跑、之後新單接續序號。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/order-numbers.php';

function expectNo(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}
function renumberCli(string $args = ''): array {
    exec('php /tools/renumber-orders.php ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
}
function lookupApi(string $term): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')) . '?order_lookup=' . rawurlencode($term));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
}
function stateApi(): array {
    $curl = curl_init(str_replace('line-webhook.php', 'api.php', getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
    return json_decode((string)curl_exec($curl), true);
}
function numbers(PDO $db): array {
    return $db->query('SELECT order_id, order_no FROM orders ORDER BY order_id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

$db = connectFarmDatabase();
orderNumbersReady($db, true);
if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'order_notifications'")->fetchColumn()) {
    require_once '/srv/workbench/lib/order-notify.php';
    orderNotifyReady($db, true);
}

// 同客戶（C05）同接單日三張單：內部單號順序和建立時間相反，要依建立時間編號。
$hex = fn(string $seed) => substr(hash('sha256', $seed), 0, 26);
$late = 'SRC-LINE-' . $hex('renum-late');      // 10:30 建立
$early = 'SRC-LINE-' . $hex('renum-early');    // 09:00 建立
$mid = 'SRC-LINE-' . $hex('renum-mid');        // 09:45 建立，已用舊格式推播 20261210-007
$sentNew = 'SRC-LINE-' . $hex('renum-sentnew'); // C06 同日，已推播新格式 C06-261210-05（沿用）
$other = 'SRC-LINE-' . $hex('renum-other');    // C06 同日另一張，要接在 05 後面
$times = [$late => '2026-12-10 10:30:00', $early => '2026-12-10 09:00:00', $mid => '2026-12-10 09:45:00',
    $sentNew => '2026-12-10 08:00:00', $other => '2026-12-10 07:00:00'];
$inbox = $db->prepare("INSERT INTO line_inbox (message_id, source_id, sender_code, raw_text, received_at) VALUES (?, ?, 'renumtest001', '小白菜 1 袋', ?)");
$order = $db->prepare("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
    VALUES (?, ?, ?, 'LINE', '2026-12-10', 'reserved', '2026-12-12')");
foreach ($times as $source => $at) {
    $inbox->execute(['renum-' . $source, $source, $at]);
    $order->execute(['ORD-' . $source, $source, in_array($source, [$sentNew, $other], true) ? 'C06' : 'C05']);
}
$notice = $db->prepare("INSERT INTO order_notifications (source_id, public_number, retry_key, status, sent_at) VALUES (?, ?, UUID(), 'sent', NOW())");
$notice->execute([$mid, '20261210-007']);
$notice->execute([$sentNew, 'C06-261210-05']);

// 改號前狀態：全部沒有編號、沒有對照表、沒有序號
$db->exec('UPDATE orders SET order_no = NULL');
$db->exec('DELETE FROM order_number_aliases');
$db->exec('DELETE FROM customer_order_number_sequences');
$total = (int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn();

[$code, $out] = renumberCli('--dry-run');
$preview = json_decode($out, true);
expectNo($code === 0 && $preview['dry_run'] === true && $preview['changed'] === $total, "預覽列出全部 $total 筆");
expectNo((int)$db->query('SELECT COUNT(*) FROM orders WHERE order_no IS NOT NULL')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM order_number_aliases')->fetchColumn() === 0, '預覽不寫入資料庫');
[, $csvPreview] = renumberCli('--dry-run --format=csv');
$planned = [];
foreach (array_slice(explode("\n", trim($csvPreview)), 1) as $line) { $c = str_getcsv($line, ',', '"', ''); $planned[$c[0]] = $c[5]; }

[$code, $out] = renumberCli();
$report = json_decode($out, true);
expectNo($code === 0 && $report['changed'] === $total, "執行：$total 筆全部編號");
expectNo($report['check']['without_number'] === 0 && $report['check']['duplicates'] === 0 && $report['check']['bad_format'] === 0,
    '沒有漏編、沒有重複、全部符合 客戶代碼-YYMMDD-NN');
$after = numbers($db);
expectNo($planned == $after, '預覽結果和實際執行一致');
expectNo($after['ORD-' . $early] === 'C05-261210-01' && $after['ORD-' . $mid] === 'C05-261210-02' && $after['ORD-' . $late] === 'C05-261210-03',
    '同客戶同日依建立時間編 01、02、03（不是依內部單號）');
expectNo($after['ORD-' . $sentNew] === 'C06-261210-05', '已推播的新格式編號沿用不改');
expectNo($after['ORD-' . $other] === 'C06-261210-06', '同客戶同日其他單接在已推播號碼之後，不撞號');
$q = $db->prepare('SELECT public_number FROM order_notifications WHERE source_id = ?');
$q->execute([$mid]);
expectNo($q->fetchColumn() === 'C05-261210-02', '通知紀錄改成新編號');
expectNo(count($report['notified_old_changed']) === 1 && $report['notified_old_changed'][0]['old'] === '20261210-007',
    '回報已推播給客戶的舊編號（1 筆）');
$seed = $db->query("SELECT order_id, customer_id, received_date, order_no FROM orders WHERE order_id = 'ORD-0001'")->fetch();
expectNo($seed && $seed['order_no'] === $seed['customer_id'] . '-' . date('ymd', strtotime($seed['received_date'])) . '-01'
    || $seed && str_starts_with($seed['order_no'], $seed['customer_id'] . '-' . date('ymd', strtotime($seed['received_date'])) . '-'),
    '舊種子單 ORD-0001 用接單日編號：' . ($seed['order_no'] ?? ''));

[$code, $found] = lookupApi('20261210-007');
expectNo($code === 200 && $found['order']['order_no'] === 'C05-261210-02' && $found['order']['matched_by'] === 'old_no:notified'
    && $found['order']['notified_old'] === ['20261210-007'], 'API 用已推播的舊編號查得到新編號');
[$code, $found] = lookupApi('ORD-0001');
expectNo($code === 200 && $found['order']['order_no'] === $seed['order_no'], 'API 用舊內部單號查得到');
[$code, $found] = lookupApi(mb_convert_kana($seed['order_no'], 'A'));
expectNo($code === 200 && $found['order']['order_id'] === 'ORD-0001', 'API 用新編號（全形也可）查得到');
[$code] = lookupApi('C99-000000-01');
expectNo($code === 404, '查不到回 404');

[$code, $out] = renumberCli();
$again = json_decode($out, true);
expectNo($code === 0 && $again['changed'] === 0 && numbers($db) == $after, '重跑不改任何編號（可重跑）');
$aliases = (int)$db->query('SELECT COUNT(*) FROM order_number_aliases')->fetchColumn();
renumberCli();
expectNo((int)$db->query('SELECT COUNT(*) FROM order_number_aliases')->fetchColumn() === $aliases, '重跑不重複寫對照表');

// 之後新單：接續序號，不和改號後的號碼重複
$db->beginTransaction();
expectNo(orderNumberAllocate($db, 'C05', '20261210') === 'C05-261210-04', '之後同客戶同日新單接續 04');
$db->rollBack();

// 還沒推播的單改客戶：讀取工作台時改成新客戶的編號，舊號進對照表；已推播的不改
$db->prepare("UPDATE orders SET customer_id = 'C07' WHERE order_id = ?")->execute(['ORD-' . $late]);
$db->prepare("UPDATE orders SET customer_id = 'C07' WHERE order_id = ?")->execute(['ORD-' . $sentNew]);
$state = stateApi();
$now = numbers($db);
expectNo(str_starts_with($now['ORD-' . $late], 'C07-261210-'), '未推播的單改客戶後換成新客戶編號：' . $now['ORD-' . $late]);
expectNo($now['ORD-' . $sentNew] === 'C06-261210-05', '已推播的單改客戶也不改號（客戶手上的號碼）');
expectNo((orderNumberLookup($db, 'C05-261210-03')['order_id'] ?? null) === 'ORD-' . $late, '改客戶前的舊編號仍查得到');
$row = array_values(array_filter($state['orders'], fn($o) => $o['id'] === $mid))[0] ?? null;
expectNo($row === null || ($row['order_no'] ?? null) === 'C05-261210-02', 'state 的訂單帶 order_no');
expectNo(isset($state['orders'][0]) && array_key_exists('order_no', $state['orders'][0]), 'state 每張訂單都有 order_no 欄位');

// 清掉測試資料
foreach (array_keys($times) as $source) {
    $db->prepare('DELETE FROM order_notifications WHERE source_id = ?')->execute([$source]);
    $db->prepare('DELETE FROM order_number_aliases WHERE order_id = ?')->execute(['ORD-' . $source]);
    $db->prepare('DELETE FROM orders WHERE order_id = ?')->execute(['ORD-' . $source]);
    $db->prepare('DELETE FROM line_inbox WHERE source_id = ?')->execute([$source]);
}
