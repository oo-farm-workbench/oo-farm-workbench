<?php
declare(strict_types=1);
/**
 * 客戶主檔擴充（第二階段）：
 * - customer_addresses：客戶可存多個送貨地址，每位客戶最多一個預設（is_default）。
 * - orders.delivery_address_id／delivery_address：訂單選用的地址（文字另存一份快照，地址改了舊單不變）。
 * - customer_payment_terms：客戶付款方式、月結天數、結帳日。
 * - company_bank_accounts：我方收款銀行帳戶（可多個，一個預設）。
 * - app_settings：小設定（例如 LINE 連續訊息合併時間）。
 * - 月銷售報表：月份×客戶×品項的數量、公斤、金額（可匯出 CSV）。
 * 建表／加欄位會隱含 commit，必須在交易外呼叫 customerMasterReady($db, true)。
 */

const PAYMENT_METHODS = ['cash' => '現金', 'transfer' => '匯款', 'monthly' => '月結', 'cod' => '貨到付款', 'other' => '其他'];

function customerMasterColumnExists(PDO $db, string $table, string $column): bool {
    $q = $db->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $q->execute([$table, $column]);
    return (bool)$q->fetchColumn();
}

function customerMasterReady(PDO $db, bool $create = false): bool {
    $tables = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('customer_addresses','customer_payment_terms','company_bank_accounts','app_settings')")
        ->fetchAll(PDO::FETCH_COLUMN);
    $column = customerMasterColumnExists($db, 'orders', 'delivery_address');
    if (count($tables) === 4 && $column) return true;
    if (!$create) return false;
    if ($db->inTransaction()) throw new LogicException('Customer master schema cannot be created inside a transaction.');
    $db->exec("CREATE TABLE IF NOT EXISTS customer_addresses (
        address_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id VARCHAR(24) NOT NULL,
        label VARCHAR(40) NOT NULL DEFAULT '',
        address VARCHAR(255) NOT NULL,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_customer_addresses_customer (customer_id, is_default)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS customer_payment_terms (
        customer_id VARCHAR(24) NOT NULL PRIMARY KEY,
        payment_method VARCHAR(16) NOT NULL DEFAULT 'transfer',
        credit_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        closing_day TINYINT UNSIGNED NULL,
        note VARCHAR(200) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS company_bank_accounts (
        account_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bank_name VARCHAR(60) NOT NULL,
        bank_code VARCHAR(10) NOT NULL DEFAULT '',
        branch VARCHAR(60) NOT NULL DEFAULT '',
        account_name VARCHAR(80) NOT NULL,
        account_no VARCHAR(40) NOT NULL,
        note VARCHAR(200) NOT NULL DEFAULT '',
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS app_settings (
        name VARCHAR(40) NOT NULL PRIMARY KEY,
        value VARCHAR(255) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!customerMasterColumnExists($db, 'orders', 'delivery_address')) {
        $db->exec('ALTER TABLE orders ADD COLUMN delivery_address_id INT UNSIGNED NULL DEFAULT NULL,
            ADD COLUMN delivery_address VARCHAR(255) NULL DEFAULT NULL');
    }
    return true;
}

function appSetting(PDO $db, string $name, string $default): string {
    if (!customerMasterReady($db)) return $default;
    $q = $db->prepare('SELECT value FROM app_settings WHERE name = ?');
    $q->execute([$name]);
    $value = $q->fetchColumn();
    return $value === false ? $default : (string)$value;
}

function appSettingSave(PDO $db, string $name, string $value): void {
    $db->prepare('INSERT INTO app_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute([$name, $value]);
}

function masterText(mixed $value, int $max, string $label, bool $required = true): string {
    if ($value !== null && !is_string($value)) throw new DomainException($label . '格式不正確。');
    $text = trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
    if ($required && $text === '') throw new DomainException('請填寫' . $label . '。');
    if (mb_strlen($text) > $max) throw new DomainException($label . '最多 ' . $max . ' 字。');
    return $text;
}

function masterCustomer(PDO $db, mixed $customer): string {
    $q = $db->prepare('SELECT customer_id FROM customers WHERE customer_id = ?');
    $q->execute([is_string($customer) ? $customer : '']);
    $id = $q->fetchColumn();
    if (!$id) throw new DomainException('找不到這位客戶。請重新讀取。');
    return $id;
}

/** customer_id => [地址…]，預設地址排第一。 */
function customerAddresses(PDO $db): array {
    if (!customerMasterReady($db)) return [];
    $map = [];
    foreach ($db->query('SELECT address_id, customer_id, label, address, is_default FROM customer_addresses
        ORDER BY customer_id, is_default DESC, address_id') as $row) {
        $row['address_id'] = (int)$row['address_id'];
        $row['is_default'] = (bool)$row['is_default'];
        $map[$row['customer_id']][] = $row;
    }
    return $map;
}

function customerDefaultAddress(PDO $db, ?string $customer): ?array {
    if (!$customer || !customerMasterReady($db)) return null;
    $q = $db->prepare('SELECT address_id, label, address FROM customer_addresses WHERE customer_id = ?
        ORDER BY is_default DESC, address_id LIMIT 1');
    $q->execute([$customer]);
    return $q->fetch() ?: null;
}

/**
 * LINE 確認訊息的送貨地址：客戶有預設地址就一律用預設地址（訊息裡寫的地址不自動蓋掉，只附註提到的地址）；
 * 沒有預設地址才用訊息裡寫的；都沒有寫「待確認」。
 */
function orderReplyAddress(?string $messageAddress, ?string $defaultAddress): string {
    $messageAddress = trim((string)$messageAddress);
    if ($defaultAddress) {
        return $defaultAddress . '（預設地址）' . ($messageAddress !== '' && $messageAddress !== $defaultAddress
            ? "\n（訊息內提到地址：{$messageAddress}；若要改送這裡，請回覆告知）" : '');
    }
    return $messageAddress !== '' ? $messageAddress : '待確認';
}

/** action：add（新增，第一個自動設預設）、update、default、delete。 */
function customerAddressSave(PDO $db, array $input): void {
    $action = $input['op'] ?? '';
    if ($action === 'add') {
        $customer = masterCustomer($db, $input['customer_id'] ?? null);
        $address = masterText($input['address'] ?? null, 255, '送貨地址');
        $label = masterText($input['label'] ?? '', 40, '地址名稱', false);
        $count = $db->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?');
        $count->execute([$customer]);
        $n = (int)$count->fetchColumn();
        if ($n >= 20) throw new DomainException('每位客戶最多 20 個送貨地址。');
        $default = $n === 0 || !empty($input['is_default']);
        if ($default) $db->prepare('UPDATE customer_addresses SET is_default = 0 WHERE customer_id = ?')->execute([$customer]);
        $db->prepare('INSERT INTO customer_addresses (customer_id, label, address, is_default) VALUES (?, ?, ?, ?)')
            ->execute([$customer, $label, $address, $default ? 1 : 0]);
        return;
    }
    $id = filter_var($input['address_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $q = $db->prepare('SELECT customer_id, is_default FROM customer_addresses WHERE address_id = ? FOR UPDATE');
    $q->execute([$id ?: 0]);
    $row = $q->fetch();
    if (!$row) throw new DomainException('找不到這個地址。請重新讀取。');
    if ($action === 'update') {
        $db->prepare('UPDATE customer_addresses SET label = ?, address = ? WHERE address_id = ?')->execute([
            masterText($input['label'] ?? '', 40, '地址名稱', false), masterText($input['address'] ?? null, 255, '送貨地址'), $id]);
    } elseif ($action === 'default') {
        $db->prepare('UPDATE customer_addresses SET is_default = (address_id = ?) WHERE customer_id = ?')->execute([$id, $row['customer_id']]);
    } elseif ($action === 'delete') {
        $db->prepare('DELETE FROM customer_addresses WHERE address_id = ?')->execute([$id]);
        if ((int)$row['is_default'] === 1) {
            // 刪掉預設地址：最早的另一個地址變預設
            $db->prepare('UPDATE customer_addresses SET is_default = 1 WHERE customer_id = ? ORDER BY address_id LIMIT 1')
                ->execute([$row['customer_id']]);
        }
    } else {
        throw new DomainException('地址操作無效。');
    }
}

/**
 * 預留時決定訂單地址：選了地址編號（要屬於這位客戶）→ 用它；手動輸入 → 用文字；都沒有 → 客戶預設地址。
 * 回傳 [address_id|null, address|null]。
 */
function orderDeliveryAddress(PDO $db, string $customer, array $input): array {
    if (!customerMasterReady($db)) return [null, null];
    $id = $input['delivery_address_id'] ?? null;
    if ($id !== null && $id !== '') {
        $q = $db->prepare('SELECT address_id, address FROM customer_addresses WHERE address_id = ? AND customer_id = ?');
        $q->execute([filter_var($id, FILTER_VALIDATE_INT) ?: 0, $customer]);
        $row = $q->fetch();
        if (!$row) throw new DomainException('送貨地址不屬於這位客戶，請重新選擇。');
        return [(int)$row['address_id'], $row['address']];
    }
    $text = masterText($input['delivery_address'] ?? '', 255, '送貨地址', false);
    if ($text !== '') return [null, $text];
    $default = customerDefaultAddress($db, $customer);
    return $default ? [(int)$default['address_id'], $default['address']] : [null, null];
}

function paymentTerms(PDO $db): array {
    if (!customerMasterReady($db)) return [];
    $map = [];
    foreach ($db->query('SELECT customer_id, payment_method, credit_days, closing_day, note FROM customer_payment_terms') as $row) {
        $row['credit_days'] = (int)$row['credit_days'];
        $row['closing_day'] = $row['closing_day'] === null ? null : (int)$row['closing_day'];
        $map[$row['customer_id']] = $row;
    }
    return $map;
}

function paymentTermsSave(PDO $db, array $input): void {
    $customer = masterCustomer($db, $input['customer_id'] ?? null);
    $method = $input['payment_method'] ?? '';
    if (!is_string($method) || !isset(PAYMENT_METHODS[$method])) throw new DomainException('付款方式無效。');
    $days = filter_var($input['credit_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 365]]);
    if ($days === false) throw new DomainException('月結天數請填 0 到 365。');
    $closing = $input['closing_day'] ?? null;
    if ($closing !== null && $closing !== '') {
        $closing = filter_var($closing, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
        if ($closing === false) throw new DomainException('結帳日請填 1 到 31（月底請填 31）。');
    } else {
        $closing = null;
    }
    $db->prepare('INSERT INTO customer_payment_terms (customer_id, payment_method, credit_days, closing_day, note) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE payment_method = VALUES(payment_method), credit_days = VALUES(credit_days),
            closing_day = VALUES(closing_day), note = VALUES(note)')
        ->execute([$customer, $method, $days, $closing, masterText($input['note'] ?? '', 200, '備註', false)]);
}

function bankAccounts(PDO $db): array {
    if (!customerMasterReady($db)) return [];
    return array_map(function ($row) {
        $row['account_id'] = (int)$row['account_id'];
        $row['is_default'] = (bool)$row['is_default'];
        return $row;
    }, $db->query('SELECT account_id, bank_name, bank_code, branch, account_name, account_no, note, is_default
        FROM company_bank_accounts ORDER BY is_default DESC, account_id')->fetchAll());
}

function bankAccountSave(PDO $db, array $input): void {
    $op = $input['op'] ?? '';
    if ($op === 'add') {
        $no = masterText($input['account_no'] ?? null, 40, '帳號');
        if (!preg_match('/^[0-9][0-9 -]{4,38}$/D', $no)) throw new DomainException('帳號只能有數字、空白或「-」。');
        $code = masterText($input['bank_code'] ?? '', 10, '銀行代碼', false);
        if ($code !== '' && !preg_match('/^\d{3,7}$/D', $code)) throw new DomainException('銀行代碼請填 3–7 位數字。');
        $first = (int)$db->query('SELECT COUNT(*) FROM company_bank_accounts')->fetchColumn() === 0;
        if ($first || !empty($input['is_default'])) $db->exec('UPDATE company_bank_accounts SET is_default = 0');
        $db->prepare('INSERT INTO company_bank_accounts (bank_name, bank_code, branch, account_name, account_no, note, is_default)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([masterText($input['bank_name'] ?? null, 60, '銀行名稱'), $code,
            masterText($input['branch'] ?? '', 60, '分行', false), masterText($input['account_name'] ?? null, 80, '戶名'), $no,
            masterText($input['note'] ?? '', 200, '備註', false), $first || !empty($input['is_default']) ? 1 : 0]);
        return;
    }
    $id = filter_var($input['account_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    $q = $db->prepare('SELECT is_default FROM company_bank_accounts WHERE account_id = ? FOR UPDATE');
    $q->execute([$id]);
    $row = $q->fetch();
    if (!$row) throw new DomainException('找不到這個收款帳戶。請重新讀取。');
    if ($op === 'default') {
        $db->prepare('UPDATE company_bank_accounts SET is_default = (account_id = ?)')->execute([$id]);
    } elseif ($op === 'delete') {
        $db->prepare('DELETE FROM company_bank_accounts WHERE account_id = ?')->execute([$id]);
        if ((int)$row['is_default'] === 1) $db->exec('UPDATE company_bank_accounts SET is_default = 1 ORDER BY account_id LIMIT 1');
    } else {
        throw new DomainException('收款帳戶操作無效。');
    }
}

// 販售日以台北時區取得，各呼叫端負責設定連線時區。
function salesReportRows(PDO $db, bool $includeReserved, bool $onlyUnposted = false): array {
    $unposted = $onlyUnposted
        ? 'AND NOT EXISTS (SELECT 1 FROM acc_documents d WHERE d.shipment_order_id=o.order_id)'
        : '';
    $snapshot = (bool)$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name = 'acc_order_price_lines'")->fetchColumn();
    $shipTime = 's.shipped_at';
    $statuses = $includeReserved ? "('shipped','reserved')" : "('shipped')";
    $priceJoin = $snapshot ? "LEFT JOIN (SELECT ps.order_id, pl.line_no, pl.estimated_amount FROM acc_order_price_sets ps
            JOIN acc_order_price_lines pl USING(price_set_id)
            WHERE ps.revision_no = (SELECT MAX(x.revision_no) FROM acc_order_price_sets x WHERE x.order_id = ps.order_id)) ap
            ON ap.order_id = o.order_id AND ap.line_no = l.line_no" : '';
    $amount = $snapshot ? 'ap.estimated_amount' : 'NULL';
    $listPrice = customerMasterColumnExists($db, 'products', 'unit_price') ? 'p.unit_price' : 'NULL';
    return $db->query("SELECT o.order_id, o.status, o.customer_id, c.display_name AS customer_name,
            l.sku_id, p.name AS product_name, p.specification, p.source_unit, p.conversion_mode, $listPrice AS unit_price,
            l.quantity, l.quantity_kg, $amount AS snapshot_amount,
            DATE(COALESCE(IF(o.status = 'shipped', $shipTime, NULL), o.delivery_date)) AS sale_date
        FROM orders o JOIN order_lines l USING(order_id) JOIN products p ON p.sku_id = l.sku_id
        LEFT JOIN customers c ON c.customer_id = o.customer_id
        LEFT JOIN shipments s ON s.order_id = o.order_id
        $priceJoin
        WHERE o.status IN $statuses $unposted")->fetchAll();
}

function salesReportLineValue(array $row): array {
    if ($row['snapshot_amount'] !== null) {
        return [(float)$row['snapshot_amount'], 'snapshot'];
    }
    if ($row['unit_price'] !== null) {
        $quantity = $row['conversion_mode'] === 'actual_weight' ? $row['quantity_kg'] : $row['quantity'];
        return [round((float)$quantity * (float)$row['unit_price'], 2), 'list'];
    }
    return [null, 'none'];
}

/**
 * 月銷售：依月份×客戶×品項加總。
 * - 已出貨（shipped）的單算銷售，月份依出貨日（shipments.shipped_at，台北時間）；沒有出貨紀錄的舊單依交貨日。
 * - include_reserved：另外列入已預留（尚未出貨）的單，月份依交貨日，標「預估」。
 * - 金額：有帳務價格快照（acc_order_price_lines）用快照金額；否則用商品售價 products.unit_price
 *   （固定包裝按訂購數量、實秤按公斤）；都沒有就是未定價（金額空白）。
 */
function salesReport(PDO $db, string $month, bool $includeReserved = false): array {
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/D', $month)) throw new DomainException('月份格式請用 YYYY-MM。');
    $from = $month . '-01';
    $until = (new DateTimeImmutable($from))->modify('first day of next month')->format('Y-m-d');
    // shipments.shipped_at 是 TIMESTAMP：暫時把連線時區設成台北，DATE() 才會是台北日期，查完還原。
    $previousZone = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
    $db->exec("SET time_zone = '+08:00'");
    $rows = salesReportRows($db, $includeReserved);
    $groups = [];
    $orders = [];
    foreach ($rows as $row) {
        if ($row['sale_date'] < $from || $row['sale_date'] >= $until) continue;
        $estimate = $row['status'] !== 'shipped';
        $key = $row['customer_id'] . '|' . $row['sku_id'] . '|' . ($estimate ? 'e' : 's');
        [$lineAmount, $priceSource] = salesReportLineValue($row);
        $groups[$key] ??= ['month' => $month, 'customer_id' => $row['customer_id'],
            'customer_name' => preg_replace('/[（(]虛構[）)]$/u', '', (string)$row['customer_name']),
            'sku_id' => $row['sku_id'], 'product' => $row['product_name'], 'specification' => $row['specification'],
            'unit' => $row['source_unit'], 'quantity' => 0.0, 'quantity_kg' => 0.0, 'amount' => 0.0,
            'unpriced_lines' => 0, 'orders' => 0, 'estimate' => $estimate, 'price_sources' => []];
        $g = &$groups[$key];
        $g['quantity'] += (float)$row['quantity'];
        $g['quantity_kg'] += (float)$row['quantity_kg'];
        if ($lineAmount === null) $g['unpriced_lines']++; else $g['amount'] += $lineAmount;
        $g['price_sources'][$priceSource] = true;
        if (!isset($orders[$key][$row['order_id']])) { $orders[$key][$row['order_id']] = true; $g['orders']++; }
        unset($g);
    }
    $list = array_values($groups);
    foreach ($list as &$g) {
        $g['quantity'] = round($g['quantity'], 3);
        $g['quantity_kg'] = round($g['quantity_kg'], 3);
        $g['amount'] = round($g['amount'], 2);
        $g['price_sources'] = array_keys($g['price_sources']);
    }
    unset($g);
    usort($list, fn($a, $b) => [$a['estimate'], $a['customer_id'], $a['sku_id']] <=> [$b['estimate'], $b['customer_id'], $b['sku_id']]);
    $sum = fn(array $rows, string $field) => round(array_sum(array_column($rows, $field)), 2);
    $byCustomer = [];
    foreach ($list as $g) {
        $c = &$byCustomer[$g['customer_id']];
        $c ??= ['customer_id' => $g['customer_id'], 'customer_name' => $g['customer_name'], 'amount' => 0.0, 'quantity_kg' => 0.0, 'lines' => 0];
        $c['amount'] = round($c['amount'] + $g['amount'], 2);
        $c['quantity_kg'] = round($c['quantity_kg'] + $g['quantity_kg'], 3);
        $c['lines']++;
        unset($c);
    }
    $months = $db->query("SELECT DISTINCT DATE_FORMAT(COALESCE(IF(o.status = 'shipped', s.shipped_at, NULL), o.delivery_date), '%Y-%m') m
        FROM orders o LEFT JOIN shipments s ON s.order_id = o.order_id WHERE o.status IN ('shipped','reserved') ORDER BY m DESC")
        ->fetchAll(PDO::FETCH_COLUMN);
    $db->prepare('SET time_zone = ?')->execute([$previousZone]);
    $sold = array_filter($list, fn($g) => !$g['estimate']);
    return ['month' => $month, 'include_reserved' => $includeReserved, 'rows' => $list,
        'customers' => array_values($byCustomer), 'months' => $months,
        'totals' => ['amount' => $sum($sold, 'amount'), 'quantity_kg' => round(array_sum(array_column($sold, 'quantity_kg')), 3),
            'estimate_amount' => $sum(array_filter($list, fn($g) => $g['estimate']), 'amount'),
            'unpriced_lines' => array_sum(array_column($list, 'unpriced_lines')), 'customers' => count($byCustomer)]];
}

function salesReportCsv(array $report): string {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['月份', '客戶代碼', '客戶', '品項代碼', '品項', '規格', '數量', '單位', '公斤', '金額（新台幣）', '訂單數', '未定價明細', '類別'], ',', '"', '');
    foreach ($report['rows'] as $r) {
        fputcsv($out, [$r['month'], $r['customer_id'], $r['customer_name'], $r['sku_id'], $r['product'], $r['specification'],
            $r['quantity'], $r['unit'], $r['quantity_kg'], number_format($r['amount'], 2, '.', ''), $r['orders'], $r['unpriced_lines'],
            $r['estimate'] ? '預估（已預留未出貨）' : '已出貨'], ',', '"', '');
    }
    fputcsv($out, [$report['month'], '', '合計（已出貨）', '', '', '', '', '', $report['totals']['quantity_kg'],
        number_format($report['totals']['amount'], 2, '.', ''), '', $report['totals']['unpriced_lines'], ''], ',', '"', '');
    rewind($out);
    return (string)stream_get_contents($out);
}
