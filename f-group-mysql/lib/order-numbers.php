<?php
declare(strict_types=1);
/**
 * 對外訂單編號：客戶代碼-YYMMDD-NN（例 C03-261217-01）。
 *
 * - 日期＝orders.received_date（接單日：LINE／電話收到訊息那天、傳真收件日）；同客戶同接單日依建立時間
 *   （LINE／電話來源收件時間、傳真建單時間；舊種子資料沒有時間就用內部單號順序）編 01、02…，超過 99 繼續 100。
 * - 內部主鍵 orders.order_id（ORD-SRC-…、ORD-0001）不變，order_lines／shipments／shipment_lines／傳真／帳務仍用它關聯，
 *   程式也一直用「'ORD-' . source_id」找單；對外編號另存 orders.order_no（UNIQUE）。
 * - 舊號查詢：order_number_aliases 記 舊號 → 新號（kind：order_id＝原本畫面上的內部單號、notified＝之前推播／產生的
 *   order_notifications 編號、previous＝客戶被改掉前的舊編號）。orderNumberLookup() 新號、舊號、內部單號、來源都查得到。
 * - LINE 已推播出去的新格式編號不再更動（客戶手上是這個號）；尚未推播的單如果客戶被改掉，會改成新客戶的編號。
 * - 沒有客戶代碼的訂單（orders.customer_id 有外鍵、NOT NULL，正常不會發生）用 C00 開頭。
 * 可重跑：已經有正確編號的單不會再改；序號表 customer_order_number_sequences 只增不減，並檢查不和既有號碼重複。
 */

const ORDER_NO_FALLBACK_CUSTOMER = 'C00';

function orderNumbersTableExists(PDO $db, string $table): bool {
    $q = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $q->execute([$table]);
    return (bool)$q->fetchColumn();
}

function orderNumbersReady(PDO $db, bool $create = false): bool {
    $column = (bool)$db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'orders' AND column_name = 'order_no'")->fetchColumn();
    $ready = $column && orderNumbersTableExists($db, 'order_number_aliases')
        && orderNumbersTableExists($db, 'customer_order_number_sequences');
    if ($ready || !$create) return $ready;
    if ($db->inTransaction()) throw new LogicException('Order number schema cannot be created inside a transaction.');
    if (!$column) {
        $db->exec('ALTER TABLE orders ADD COLUMN order_no VARCHAR(32) NULL DEFAULT NULL AFTER order_id,
            ADD UNIQUE KEY uq_orders_order_no (order_no)');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS order_number_aliases (
        old_no VARCHAR(64) NOT NULL PRIMARY KEY,
        order_id VARCHAR(40) NOT NULL,
        new_no VARCHAR(32) NOT NULL,
        kind VARCHAR(16) NOT NULL,
        notified TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_order_number_aliases_order (order_id),
        KEY idx_order_number_aliases_new (new_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec('CREATE TABLE IF NOT EXISTS customer_order_number_sequences (
        customer_id VARCHAR(24) NOT NULL, number_date CHAR(8) NOT NULL, last_number INT NOT NULL,
        PRIMARY KEY (customer_id, number_date)
    ) ENGINE=InnoDB');
    return true;
}

function orderNumberFormat(string $customer, string $ymd, int $sequence): string {
    return $customer . '-' . substr($ymd, 2) . '-' . str_pad((string)$sequence, 2, '0', STR_PAD_LEFT);
}

/** 號碼是否已被別張單用掉（訂單、通知、對照表的舊號都算）。 */
function orderNumberTaken(PDO $db, string $number, ?string $exceptOrderId = null): bool {
    $q = $db->prepare('SELECT order_id FROM orders WHERE order_no = ?');
    $q->execute([$number]);
    $owner = $q->fetchColumn();
    if ($owner !== false && $owner !== $exceptOrderId) return true;
    $q = $db->prepare('SELECT order_id FROM order_number_aliases WHERE old_no = ?');
    $q->execute([$number]);
    $owner = $q->fetchColumn();
    if ($owner !== false && $owner !== $exceptOrderId) return true;
    if (orderNumbersTableExists($db, 'order_notifications')) {
        $q = $db->prepare('SELECT source_id FROM order_notifications WHERE public_number = ?');
        $q->execute([$number]);
        $source = $q->fetchColumn();
        if ($source !== false) {
            $q = $db->prepare('SELECT order_id FROM orders WHERE source_id = ?');
            $q->execute([$source]);
            if ($q->fetchColumn() !== $exceptOrderId) return true;
        }
    }
    return false;
}

/** 從客戶＋接單日的序號表拿下一個沒被用過的號碼（必須在交易內，序號列會被鎖住）。 */
function orderNumberAllocate(PDO $db, string $customer, string $ymd, ?string $orderId = null): string {
    $bump = $db->prepare('INSERT INTO customer_order_number_sequences (customer_id, number_date, last_number) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE last_number = last_number + 1');
    $read = $db->prepare('SELECT last_number FROM customer_order_number_sequences WHERE customer_id = ? AND number_date = ?');
    for ($i = 0; $i < 1000; $i++) {
        $bump->execute([$customer, $ymd]);
        $read->execute([$customer, $ymd]);
        $number = orderNumberFormat($customer, $ymd, (int)$read->fetchColumn());
        if (!orderNumberTaken($db, $number, $orderId)) return $number;
    }
    throw new RuntimeException('無法產生訂單編號：' . $customer . ' ' . $ymd . ' 的序號都被占用。');
}

/** 已用掉的號碼要讓序號表跟上（之後新單從下一號開始）。 */
function orderNumberBumpSequence(PDO $db, string $number): void {
    if (!preg_match('/^(.+)-(\d{6})-(\d{2,})$/D', $number, $m)) return;
    $db->prepare('INSERT INTO customer_order_number_sequences (customer_id, number_date, last_number) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number))')
        ->execute([$m[1], '20' . $m[2], (int)$m[3]]);
}

function orderNumberAlias(PDO $db, string $old, string $orderId, string $new, string $kind, bool $notified = false): void {
    if ($old === '' || $old === $new) return;
    $db->prepare('INSERT INTO order_number_aliases (old_no, order_id, new_no, kind, notified) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE notified = IF(order_id = VALUES(order_id), GREATEST(notified, VALUES(notified)), notified),
            new_no = IF(order_id = VALUES(order_id), VALUES(new_no), new_no)')
        ->execute([$old, $orderId, $new, $kind, $notified ? 1 : 0]);
}

/** 建立時間：LINE／電話／LINE 語音來源的收件時間、傳真建單時間；沒有就空（同日排最前面，依內部單號）。 */
function orderNumberCreatedTimes(PDO $db): array {
    $times = [];
    foreach (['line_inbox', 'phone_inbox', 'line_audio_jobs'] as $table) {
        if (!orderNumbersTableExists($db, $table)) continue;
        foreach ($db->query("SELECT source_id AS k, received_at AS t FROM $table") as $row) {
            $times['src:' . $row['k']] ??= (string)$row['t'];
        }
    }
    if (orderNumbersTableExists($db, 'fax_order_links')) {
        foreach ($db->query('SELECT order_id AS k, created_at AS t FROM fax_order_links') as $row) {
            $times['ord:' . $row['k']] ??= (string)$row['t'];
        }
    }
    return $times;
}

/**
 * 補齊／修正對外編號。$onlyOrderId 只處理一張單（預留時用）。$dryRun 只算不寫（CLI 預覽）。
 * 回傳每一筆變更：order_id, source_id, customer_id, received_date, old_no（原本畫面／通知上的號碼）, new_no, action, notified_old。
 */
function orderNumbersSync(PDO $db, ?string $onlyOrderId = null, bool $dryRun = false): array {
    if (!orderNumbersReady($db)) return [];
    $notifications = [];
    if (orderNumbersTableExists($db, 'order_notifications')) {
        foreach ($db->query('SELECT source_id, public_number, status FROM order_notifications') as $row) {
            $notifications[$row['source_id']] = $row;
        }
    }
    $aliasedIds = array_flip($db->query("SELECT old_no FROM order_number_aliases WHERE kind = 'order_id'")
        ->fetchAll(PDO::FETCH_COLUMN));
    $sql = 'SELECT order_id, source_id, customer_id, received_date, order_no FROM orders';
    $ownTransaction = !$dryRun && !$db->inTransaction();
    if ($ownTransaction) $db->beginTransaction();
    $changes = [];
    try {
        if ($onlyOrderId !== null) {
            $q = $db->prepare($sql . ' WHERE order_id = ? FOR UPDATE');
            $q->execute([$onlyOrderId]);
            $rows = $q->fetchAll();
        } else {
            $rows = $db->query($sql . ($dryRun ? '' : ' FOR UPDATE'))->fetchAll();
        }
        $times = orderNumberCreatedTimes($db);
        foreach ($rows as &$row) {
            $row['created'] = $times['src:' . $row['source_id']] ?? $times['ord:' . $row['order_id']] ?? '';
        }
        unset($row);
        // 同客戶同日依建立時間：接單日 → 建立時間（沒有時間的舊資料排前面）→ 內部單號
        usort($rows, fn($a, $b) => [$a['received_date'], $a['created'], $a['order_id']]
            <=> [$b['received_date'], $b['created'], $b['order_id']]);
        $planned = [];
        $counters = [];
        $seqRead = $db->prepare('SELECT last_number FROM customer_order_number_sequences WHERE customer_id = ? AND number_date = ?');
        // 第 1 輪：已推播／已產生的新格式通知編號直接沿用（客戶手上就是這個號）。
        // 第 2 輪：其他沒有編號、或客戶被改掉（還沒推播）的單依序配新號；補對照表、通知改成新號。
        foreach ([1, 2] as $pass) {
            foreach ($rows as &$row) {
                $customer = trim((string)$row['customer_id']) !== '' ? (string)$row['customer_id'] : ORDER_NO_FALLBACK_CUSTOMER;
                $ymd = str_replace('-', '', substr((string)$row['received_date'], 0, 10));
                $notice = $notifications[$row['source_id']] ?? null;
                $current = $row['order_no'];
                $sentCurrent = $notice && $notice['status'] === 'sent' && $notice['public_number'] === $current;
                $mismatch = $current !== null && !str_starts_with($current, $customer . '-') && !$sentCurrent;
                $new = null;
                $action = null;
                if ($pass === 1 && $current === null && $notice && $notice['public_number'] !== null
                    && preg_match('/^' . preg_quote($customer, '/') . '-\d{6}-\d{2,}$/D', $notice['public_number'])
                    && !isset($planned[$notice['public_number']])
                    && !orderNumberTaken($db, $notice['public_number'], $row['order_id'])) {
                    $new = $notice['public_number'];
                    $action = 'adopt_notified';
                } elseif ($pass === 2 && ($current === null || $mismatch)) {
                    if ($dryRun) {
                        // 預覽：照序號表目前的值往下算，和實際執行的結果一樣
                        $key = $customer . '|' . $ymd;
                        if (!isset($counters[$key])) {
                            $seqRead->execute([$customer, $ymd]);
                            $counters[$key] = max($counters[$key] ?? 0, (int)$seqRead->fetchColumn());
                        }
                        do {
                            $new = orderNumberFormat($customer, $ymd, ++$counters[$key]);
                        } while (isset($planned[$new]) || orderNumberTaken($db, $new, $row['order_id']));
                    } else {
                        $new = orderNumberAllocate($db, $customer, $ymd, $row['order_id']);
                    }
                    $action = $current === null ? 'assign' : 'customer_changed';
                }
                if ($new !== null) {
                    $planned[$new] = true;
                    if ($dryRun && $action === 'adopt_notified' && preg_match('/^(.+)-(\d{6})-(\d{2,})$/D', $new, $m)) {
                        $key = $m[1] . '|20' . $m[2];
                        if (!isset($counters[$key])) {
                            $seqRead->execute([$m[1], '20' . $m[2]]);
                            $counters[$key] = (int)$seqRead->fetchColumn();
                        }
                        $counters[$key] = max($counters[$key], (int)$m[3]);
                    }
                    $old = $current ?? ($notice['public_number'] ?? null) ?? $row['order_id'];
                    $changes[] = ['order_id' => $row['order_id'], 'source_id' => $row['source_id'], 'customer_id' => $customer,
                        'received_date' => $row['received_date'], 'created' => $row['created'], 'old_no' => $old,
                        'new_no' => $new, 'action' => $action,
                        'notified_old' => $notice && $notice['status'] === 'sent' && $notice['public_number'] !== $new
                            ? $notice['public_number'] : null];
                    if (!$dryRun) {
                        $db->prepare('UPDATE orders SET order_no = ? WHERE order_id = ?')->execute([$new, $row['order_id']]);
                        orderNumberBumpSequence($db, $new);
                        if ($current !== null) orderNumberAlias($db, $current, $row['order_id'], $new, 'previous');
                        $db->prepare('UPDATE order_number_aliases SET new_no = ? WHERE order_id = ?')->execute([$new, $row['order_id']]);
                    }
                    $row['order_no'] = $new;
                }
                if ($pass === 2 && $row['order_no'] !== null && !$dryRun) {
                    // 內部單號 → 新編號（舊畫面、舊報表上看到的是內部單號）
                    if (!isset($aliasedIds[$row['order_id']])) {
                        orderNumberAlias($db, $row['order_id'], $row['order_id'], $row['order_no'], 'order_id');
                        $aliasedIds[$row['order_id']] = true;
                    }
                    // 通知上的舊號 → 新號；通知改用新號（之後重試推播、畫面都用新號）
                    if ($notice && $notice['public_number'] !== null && $notice['public_number'] !== $row['order_no']) {
                        orderNumberAlias($db, $notice['public_number'], $row['order_id'], $row['order_no'], 'notified',
                            $notice['status'] === 'sent');
                        $db->prepare('UPDATE order_notifications SET public_number = ? WHERE source_id = ?')
                            ->execute([$row['order_no'], $row['source_id']]);
                        $notifications[$row['source_id']]['public_number'] = $row['order_no'];
                    }
                }
            }
            unset($row);
        }
        if ($ownTransaction) $db->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return $changes;
}

/** 工作台讀取時補編號：只有出現沒編號／客戶被改掉的單才跑；失敗只記 log，不影響畫面。 */
function orderNumbersSweep(PDO $db): void {
    if ($db->inTransaction() || !orderNumbersReady($db)) return;
    try {
        $pending = (int)$db->query("SELECT COUNT(*) FROM orders WHERE order_no IS NULL
            OR LEFT(order_no, CHAR_LENGTH(customer_id) + 1) <> CONCAT(customer_id, '-')")->fetchColumn();
        if ($pending === 0) return;
        if (!$db->query("SELECT GET_LOCK('oo-order-numbers', 2)")->fetchColumn()) return;
        try { orderNumbersSync($db); } finally { $db->query("SELECT RELEASE_LOCK('oo-order-numbers')"); }
    } catch (Throwable $e) {
        error_log('order number sweep: ' . $e->getMessage());
    }
}

/** 取得一張單的對外編號（預留時在交易內呼叫，沒有就配）；還沒升級資料庫時回 null。 */
function orderNumberFor(PDO $db, string $orderId): ?string {
    if (!orderNumbersReady($db)) return null;
    orderNumbersSync($db, $orderId);
    $q = $db->prepare('SELECT order_no FROM orders WHERE order_id = ?');
    $q->execute([$orderId]);
    $number = $q->fetchColumn();
    return $number === false ? null : $number;
}

/** order_id → ['order_no' => …, 'source_id' => …, 'old' => [舊號…], 'notified_old' => [已推播給客戶的舊號…]] */
function orderNumberMap(PDO $db): array {
    if (!orderNumbersReady($db)) return [];
    $map = [];
    foreach ($db->query('SELECT order_id, source_id, order_no FROM orders WHERE order_no IS NOT NULL') as $row) {
        $map[$row['order_id']] = ['order_no' => $row['order_no'], 'source_id' => $row['source_id'], 'old' => [], 'notified_old' => []];
    }
    foreach ($db->query('SELECT old_no, order_id, notified FROM order_number_aliases ORDER BY created_at, old_no') as $row) {
        if (!isset($map[$row['order_id']])) continue;
        $map[$row['order_id']]['old'][] = $row['old_no'];
        if ((int)$row['notified'] === 1) $map[$row['order_id']]['notified_old'][] = $row['old_no'];
    }
    return $map;
}

/** 用新號、舊號（已推播的 YYYYMMDD-NNN、舊內部單號 ORD-0001…）、內部單號或來源編號找訂單。 */
function orderNumberLookup(PDO $db, string $term): ?array {
    $term = trim(mb_convert_kana($term, 'as'));
    if ($term === '' || mb_strlen($term) > 64) return null;
    $ready = orderNumbersReady($db);
    $select = 'SELECT o.order_id, o.source_id, ' . ($ready ? 'o.order_no' : 'NULL AS order_no') . ', o.customer_id,
        c.display_name AS customer_name, o.channel, o.status, o.received_date, o.delivery_date
        FROM orders o LEFT JOIN customers c ON c.customer_id = o.customer_id';
    $columns = $ready ? ['o.order_no' => 'order_no'] : [];
    $columns += ['o.order_id' => 'order_id', 'o.source_id' => 'source_id'];
    $order = null;
    $matched = null;
    foreach ($columns as $column => $label) {
        $q = $db->prepare("$select WHERE $column = ?");
        $q->execute([$term]);
        if ($order = $q->fetch()) { $matched = $label; break; }
    }
    if (!$order && $ready) {
        $q = $db->prepare('SELECT order_id, kind FROM order_number_aliases WHERE old_no = ?');
        $q->execute([$term]);
        if ($alias = $q->fetch()) {
            $q = $db->prepare("$select WHERE o.order_id = ?");
            $q->execute([$alias['order_id']]);
            $order = $q->fetch() ?: null;
            $matched = 'old_no:' . $alias['kind'];
        }
    }
    if (!$order) return null;
    $order['matched_by'] = $matched;
    $order['old_numbers'] = [];
    $order['notified_old'] = [];
    if ($ready) {
        $q = $db->prepare('SELECT old_no, notified FROM order_number_aliases WHERE order_id = ? ORDER BY created_at, old_no');
        $q->execute([$order['order_id']]);
        foreach ($q as $row) {
            $order['old_numbers'][] = $row['old_no'];
            if ((int)$row['notified'] === 1) $order['notified_old'][] = $row['old_no'];
        }
    }
    return $order;
}

/** 帳務等「用單號搜尋」的地方：關鍵字（新號、舊號、片段）對應到的內部單號。 */
function orderNumberSearchIds(PDO $db, string $term, int $limit = 200): array {
    $term = trim($term);
    if ($term === '' || !orderNumbersReady($db)) return [];
    $like = '%' . addcslashes($term, '%_\\') . '%';
    $q = $db->prepare("SELECT order_id FROM orders WHERE order_no LIKE ?
        UNION SELECT order_id FROM order_number_aliases WHERE old_no LIKE ? LIMIT $limit");
    $q->execute([$like, $like]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}
