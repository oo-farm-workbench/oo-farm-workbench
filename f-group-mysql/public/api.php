<?php
declare(strict_types=1);
require_once __DIR__ . '/workbench-bootstrap.php';
require_once __DIR__ . '/voice-order-fields.php';
require_once dirname(__DIR__) . '/lib/order-notify.php';
require_once dirname(__DIR__) . '/lib/line-customer.php';
require_once dirname(__DIR__) . '/lib/inbox-filter.php';
require_once dirname(__DIR__) . '/lib/accounting.php';
require_once dirname(__DIR__) . '/lib/order-drafts.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// 待辦刪除用的欄位：舊資料庫沒有就自動補上（ALTER 會隱含 commit，必須在交易外執行）。
function inboxDismissReady(PDO $db, bool $create = false): bool {
    $ready = true;
    foreach (['line_inbox', 'phone_inbox'] as $table) {
        $stmt = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
            AND table_name = ? AND column_name = 'dismissed_at'");
        $stmt->execute([$table]);
        if ($stmt->fetchColumn()) continue;
        if (!$create) { $ready = false; continue; }
        $db->exec("ALTER TABLE `$table` ADD COLUMN dismissed_at DATETIME NULL DEFAULT NULL");
    }
    return $ready;
}

// 示範單（SRC-DEMO-*）是寫死在 seed.js 的資料，刪除時記在這張表，前端依清單隱藏。
function demoDismissed(PDO $db, bool $create = false): array {
    if ($create) {
        $db->exec("CREATE TABLE IF NOT EXISTS demo_dismissed (
            source_id VARCHAR(40) CHARACTER SET ascii PRIMARY KEY,
            dismissed_at DATETIME NOT NULL
        ) ENGINE=InnoDB");
    } elseif (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name = 'demo_dismissed'")->fetchColumn()) {
        return [];
    }
    return $db->query("SELECT source_id FROM demo_dismissed ORDER BY source_id")->fetchAll(PDO::FETCH_COLUMN);
}

// 垃圾桶：被刪除的 LINE／電話來源（示範單由前端依 dismissed_demo 顯示）。
function inboxTrash(PDO $db, bool $dismissReady): array {
    if (!$dismissReady) return [];
    return $db->query("SELECT * FROM (
            SELECT source_id, 'LINE' AS channel, raw_text, received_at, dismissed_at FROM line_inbox WHERE dismissed_at IS NOT NULL
            UNION ALL
            SELECT source_id, 'PHONE' AS channel, raw_text, received_at, dismissed_at FROM phone_inbox WHERE dismissed_at IS NOT NULL
        ) t ORDER BY dismissed_at DESC, source_id LIMIT 100")->fetchAll();
}

function demoTrash(PDO $db): array {
    if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name = 'demo_dismissed'")->fetchColumn()) return [];
    return $db->query("SELECT source_id, dismissed_at FROM demo_dismissed ORDER BY dismissed_at DESC")->fetchAll();
}

// 多品項出貨明細：shipments 一單一列（整單共用照片、確認人），每個品項的批號與數量記在 shipment_lines。
// 舊資料庫沒有這張表就自動建立（CREATE 會隱含 commit，必須在交易外執行）；舊出貨紀錄沒有明細列，顯示時沿用 shipments 本身的欄位。
function shipmentLinesReady(PDO $db, bool $create = false): bool {
    if ($db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name = 'shipment_lines'")->fetchColumn()) return true;
    if (!$create) return false;
    // 外鍵欄位的字元集要和 shipments 一致，正式站的舊表照它原本的設定。
    $column = $db->prepare("SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'shipments' AND column_name = ?");
    $charset = function (string $name) use ($column): string {
        $column->execute([$name]);
        $row = $column->fetch(PDO::FETCH_NUM);
        return $row && preg_match('/^\w+$/D', (string)$row[0]) && preg_match('/^\w+$/D', (string)$row[1])
            ? " CHARACTER SET $row[0] COLLATE $row[1]" : '';
    };
    $db->exec("CREATE TABLE IF NOT EXISTS shipment_lines (
        order_id VARCHAR(40)" . $charset('order_id') . " NOT NULL,
        line_no SMALLINT UNSIGNED NOT NULL,
        sku_id VARCHAR(24)" . $charset('sku_id') . " NOT NULL,
        lot_reference VARCHAR(64) NOT NULL,
        quantity DECIMAL(12,3) NOT NULL,
        quantity_kg DECIMAL(12,3) NOT NULL,
        PRIMARY KEY (order_id, line_no),
        INDEX idx_shipment_lines_sku (sku_id),
        FOREIGN KEY (order_id) REFERENCES shipments (order_id),
        FOREIGN KEY (sku_id) REFERENCES products (sku_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return true;
}

function state(PDO $db): array {
    $dismissReady = inboxDismissReady($db);
    // 對外訂單編號（lib/order-numbers.php）：讀取時補上新進、還沒編號的單（交易中不跑）。
    orderNumbersSweep($db);
    $numbers = orderNumberMap($db);
    $products = $db->query("SELECT p.sku_id, p.name, p.category, p.specification AS spec,
        p.barcode, p.source_unit, p.conversion_mode AS mode, p.kg_per_unit AS factor,
        a.on_hand_kg, a.reserved_kg FROM products p JOIN inventory_availability a USING(sku_id)
        ORDER BY p.sku_id")->fetchAll();
    // 一單一筆，明細放在 lines；sku／quantity／quantity_kg 是第 1 項（給舊版前端相容用）。
    $orders = [];
    $masterReady = customerMasterReady($db);
    foreach ($db->query("SELECT o.source_id AS id, o.order_id, l.line_no, l.sku_id AS sku, l.quantity,
        l.quantity_kg, o.delivery_date AS date, o.channel, o.status, o.customer_id,
        " . ($masterReady ? "o.delivery_address, o.delivery_address_id" : "NULL AS delivery_address, NULL AS delivery_address_id") . "
        FROM orders o JOIN order_lines l USING(order_id)
        WHERE o.status IN ('reserved','shipped','cancelled')
        AND (o.source_id LIKE 'SRC-DEMO-%' OR o.source_id LIKE 'SRC-LINE-%' OR o.source_id LIKE 'SRC-PHONE-%')
        ORDER BY o.order_id, l.line_no") as $row) {
        $orders[$row['id']] ??= ['id' => $row['id'], 'sku' => $row['sku'], 'quantity' => $row['quantity'],
            'quantity_kg' => $row['quantity_kg'], 'date' => $row['date'], 'channel' => $row['channel'],
            'status' => $row['status'], 'order_no' => $numbers[$row['order_id']]['order_no'] ?? null,
            'notified_old' => $numbers[$row['order_id']]['notified_old'] ?? [], 'customer_id' => $row['customer_id'],
            'delivery_address' => $row['delivery_address'],
            'delivery_address_id' => $row['delivery_address_id'] === null ? null : (int)$row['delivery_address_id'], 'lines' => []];
        $orders[$row['id']]['lines'][] = ['line_no' => (int)$row['line_no'], 'sku' => $row['sku'],
            'quantity' => $row['quantity'], 'quantity_kg' => $row['quantity_kg']];
    }
    $notifications = orderNotifyState($db);
    foreach ($orders as $key => &$order) $order['notification'] = $notifications[$key] ?? null;
    unset($order);
    $orders = array_values($orders);
    // 出貨紀錄一個品項一列（同一單的列 order_id 相同）；舊紀錄沒有 shipment_lines，用 shipments 本身的品項。
    $shipments = $db->query(shipmentLinesReady($db)
        ? "SELECT s.order_id, COALESCE(sl.line_no, 1) AS line_no, COALESCE(sl.sku_id, s.sku_id) AS sku_id,
            COALESCE(sl.lot_reference, s.lot_reference) AS lot_reference, COALESCE(sl.quantity, s.quantity) AS quantity,
            COALESCE(sl.quantity_kg, s.quantity_kg) AS quantity_kg, s.operator_name, s.shipped_at
            FROM shipments s LEFT JOIN shipment_lines sl ON sl.order_id = s.order_id
            ORDER BY s.shipped_at DESC, s.order_id, line_no"
        : "SELECT s.order_id, 1 AS line_no, s.sku_id, s.lot_reference, s.quantity, s.quantity_kg,
            s.operator_name, s.shipped_at FROM shipments s ORDER BY s.shipped_at DESC, s.order_id")->fetchAll();
    $shipAddresses = $masterReady ? $db->query("SELECT o.order_id, COALESCE(o.delivery_address,
            (SELECT a.address FROM customer_addresses a WHERE a.customer_id = o.customer_id ORDER BY a.is_default DESC, a.address_id LIMIT 1))
        FROM orders o JOIN shipments s USING(order_id)")->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    foreach ($shipments as &$shipment) {
        $shipment['order_no'] = $numbers[$shipment['order_id']]['order_no'] ?? null;
        $shipment['delivery_address'] = $shipAddresses[$shipment['order_id']] ?? null;
    }
    unset($shipment);
    $receipts = $db->query("SELECT receipt_id, sku_id, lot_reference, quantity, quantity_kg,
        operator_name, received_at FROM receipts ORDER BY received_at DESC, receipt_id DESC LIMIT 25")->fetchAll();
    $customers = $db->query("SELECT customer_id, display_name FROM customers ORDER BY customer_id")->fetchAll();
    $lineSources = $db->query("SELECT i.source_id, i.sender_code, i.raw_text, i.received_at, i.unsent_at, o.customer_id,
        o.customer_id AS order_customer
        FROM line_inbox i LEFT JOIN orders o ON o.source_id = i.source_id
        WHERE (i.unsent_at IS NULL OR o.status IN ('reserved','shipped'))
        " . ($dismissReady ? "AND i.dismissed_at IS NULL" : "") . "
        ORDER BY i.received_at DESC, i.source_id DESC LIMIT 100")->fetchAll();
    $hasAudioKey = (bool)$db->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'phone_inbox' AND column_name = 'audio_key'")->fetchColumn();
    $phoneSources = $db->query("SELECT i.source_id, i.raw_text, i.received_at, i.call_date,
        " . ($hasAudioKey ? "i.audio_key IS NOT NULL" : "FALSE") . " AS has_audio,
        COALESCE(o.customer_id, i.customer_id) AS customer_id, o.customer_id AS order_customer, i.sku_id AS sku, i.quantity, i.source_unit,
        i.weight_kg AS weight, i.delivery_date AS date, i.review_note
        FROM phone_inbox i LEFT JOIN orders o ON o.source_id = i.source_id
        " . ($dismissReady ? "WHERE i.dismissed_at IS NULL" : "") . "
        ORDER BY i.received_at DESC, i.source_id DESC LIMIT 100")->fetchAll();
    // LINE 文字訊息沒有存擷取結果，這裡用和語音同一套規則即時擷取；語音草稿缺的欄位也用新規則補。
    $orderFill = function (array $source, string $text, string $date) use ($customers, $products): array {
        $fields = extractVoiceOrder($text, new DateTimeImmutable($date), $customers,
            array_map(fn($p) => ['sku_id' => $p['sku_id'], 'name' => $p['name'], 'source_unit' => $p['source_unit'],
                'specification' => $p['spec'], 'conversion_mode' => $p['mode'], 'kg_per_unit' => $p['factor']], $products));
        $source['customer_id'] ??= $fields['customer_id'];
        if (empty($source['sku'])) {
            $source['sku'] = $fields['sku_id'];
            $source['quantity'] = $fields['quantity'];
            $source['source_unit'] = $fields['source_unit'];
            $source['weight'] = $fields['weight_kg'];
            $source['review_note'] = $fields['review_note'];
            $source['lines'] = $fields['lines'];
        } else {
            $source['lines'] = [['sku_id' => $source['sku'], 'name' => null, 'quantity' => $source['quantity'],
                'source_unit' => $source['source_unit'], 'weight_kg' => $source['weight']]];
        }
        $source['date'] ??= $fields['delivery_date'];
        return $source;
    };
    foreach ($lineSources as &$lineSource) {
        $lineSource = $orderFill($lineSource + ['sku' => null, 'date' => null], (string)$lineSource['raw_text'],
            substr($lineSource['received_at'], 0, 10));
    }
    unset($lineSource);
    foreach ($phoneSources as &$phoneSource) {
        $phoneSource = $orderFill($phoneSource, (string)$phoneSource['raw_text'], (string)$phoneSource['call_date']);
    }
    unset($phoneSource);
    // LINE 語音轉成的草稿也放在 phone_inbox；這裡補上來源與處理中／失敗的語音。
    $lineAudioJobs = [];
    if ($db->query("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'line_audio_jobs'")->fetchColumn()) {
        $voiceOrigins = [];
        foreach ($db->query("SELECT source_id, sender_code FROM line_audio_jobs WHERE status = 'done'") as $row) {
            $voiceOrigins[$row['source_id']] = $row['sender_code'];
        }
        foreach ($phoneSources as &$phoneSource) {
            if (array_key_exists($phoneSource['source_id'], $voiceOrigins)) {
                $phoneSource['via'] = 'LINE';
                $phoneSource['sender_code'] = $voiceOrigins[$phoneSource['source_id']];
            }
        }
        unset($phoneSource);
        $lineAudioJobs = $db->query("SELECT source_id, sender_code, received_at, status, attempts, last_error
            FROM line_audio_jobs WHERE status IN ('queued','processing','retry','failed')
            ORDER BY received_at DESC LIMIT 20")->fetchAll();
    }
    // LINE 綁定的客戶（lib/line-customer.php）：訂單還沒有客戶時自動帶入，標記 customer_from_link。
    $lineLinks = lineCustomerLinkState($db);
    $linkBySender = array_column($lineLinks['links'], 'customer_id', 'sender_code');
    $lineSources = array_map(fn($s) => lineCustomerApplyLink($s, $linkBySender), $lineSources);
    $phoneSources = array_map(fn($s) => lineCustomerApplyLink($s, $linkBySender), $phoneSources);
    // 過濾（lib/inbox-filter.php）：沒有商品／數量／交期／改單訊號的訊息（rich menu、寒暄、詢價、綁定回覆、關鍵字）改放「已過濾」。
    $filterKeywords = inboxFilterKeywords($db);
    $filterKept = inboxFilterKept($db);
    // 已經有訂單（任何狀態、即使沒有明細）的來源不過濾
    $orderIds = array_flip(array_merge(array_column($orders, 'id'), $db->query("SELECT source_id FROM orders
        WHERE source_id LIKE 'SRC-LINE-%' OR source_id LIKE 'SRC-PHONE-%'")->fetchAll(PDO::FETCH_COLUMN)));
    $filterContext = ['customers' => $customers, 'products' => $products,
        'awaiting_spec' => orderDraftAwaitingSpec($lineSources, $orderIds)];
    [$lineSources, $filteredLine] = inboxFilterSplit($lineSources, 'LINE', $filterKeywords, $filterKept, $orderIds, $filterContext);
    [$phoneSources, $filteredPhone] = inboxFilterSplit($phoneSources, 'PHONE', $filterKeywords, $filterKept, $orderIds, $filterContext);
    // 同一 LINE 帳號連續傳來的訊息合併成一筆草稿（lib/order-drafts.php）
    $draftState = orderDraftState($db);
    // LINE 語音：客戶回「確認」（lib/voice-order-ack.php 標記的訂購語音），覆核卡同樣顯示「客戶已確認」
    foreach ($phoneSources as &$phoneSource) {
        $phoneSource['customer_confirmed_at'] = $draftState['confirmations'][$phoneSource['source_id']] ?? null;
    }
    unset($phoneSource);
    $lineSources = orderDraftGroup($lineSources, $draftState, $orderIds);
    $memberIds = [];
    foreach ($lineSources as $s) foreach ($s['merged_member_ids'] ?? [] as $m) $memberIds[] = $m;
    if ($memberIds) {
        $texts = $db->prepare('SELECT source_id, raw_text, received_at FROM line_inbox WHERE source_id IN ('
            . implode(',', array_fill(0, count($memberIds), '?')) . ')');
        $texts->execute($memberIds);
        $memberRows = array_column($texts->fetchAll(), null, 'source_id');
        foreach ($lineSources as &$s) {
            if (empty($s['merged_member_ids'])) continue;
            $group = [['source_id' => $s['source_id'], 'raw_text' => $s['raw_text'], 'received_at' => $s['received_at']]];
            foreach ($s['merged_member_ids'] as $m) if (isset($memberRows[$m])) $group[] = $memberRows[$m];
            usort($group, fn($a, $b) => strcmp((string)$a['received_at'], (string)$b['received_at']));
            $s['merged_sources'] = $group;
            $s['merged_count'] = count($group);
            unset($s['merged_member_ids']);
        }
        unset($s);
    }
    // LINE 傳來的圖片／PDF：處理中與失敗的列出來（保存好的直接出現在「已保存的傳真」清單）。
    $lineFileJobs = [];
    if ($db->query("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'line_file_jobs'")->fetchColumn()) {
        $lineFileJobs = $db->query("SELECT message_id, kind, file_name, received_at, status, last_error
            FROM line_file_jobs WHERE status IN ('queued','processing','retry')
               OR (status = 'failed' AND updated_at >= NOW() - INTERVAL 3 DAY)
            ORDER BY received_at DESC LIMIT 20")->fetchAll();
    }
    $faxOrders = [];
    $reservedFaxOrders = [];
    $faxModule = dirname(__DIR__) . '/lib/fax-pending-orders.php';
    if (is_file($faxModule)) {
        require_once dirname(__DIR__) . '/lib/fax-recognition.php';
    }
    if (is_file($faxModule) && faxIntegrationEnabled($db)) {
        require_once $faxModule;
        if (faxOrderSchemaReady($db)) {
            foreach (faxOrderQueues($db) as $faxOrder) {
                $faxOrder['order_no'] = $numbers[$faxOrder['order_id']]['order_no'] ?? null;
                if ($faxOrder['status'] === 'reserved') {
                    $reservedFaxOrders[] = $faxOrder;
                } else {
                    $faxOrders[] = $faxOrder;
                }
            }
        }
    }
    return ['products' => $products, 'orders' => $orders, 'shipments' => $shipments, 'receipts' => $receipts,
        'fax_pending_orders' => $faxOrders, 'fax_reserved_orders' => $reservedFaxOrders,
        'customers' => $customers, 'line_sources' => $lineSources, 'phone_sources' => $phoneSources,
        'line_audio_jobs' => $lineAudioJobs,
        'line_file_jobs' => $lineFileJobs,
        'line_links' => $lineLinks['links'], 'line_link_pending' => $lineLinks['pending'],
        'line_names' => (object)lineProfileNames($db),
        'line_broadcast' => lineBroadcastState($db),
        'dismissed_demo' => demoDismissed($db),
        'trash' => array_merge(inboxTrash($db, $dismissReady), demoTrash($db)),
        'filtered' => array_merge($filteredLine, $filteredPhone), 'filter_keywords' => $filterKeywords,
        'draft_merge_minutes' => $draftState['window'], 'draft_splits' => array_keys($draftState['splits']),
        'customer_addresses' => (object)customerAddresses($db), 'payment_terms' => (object)paymentTerms($db),
        'bank_accounts' => bankAccounts($db), 'payment_methods' => PAYMENT_METHODS,
        'line_ready' => (bool)getenv('OO_FARM_LINE_CHANNEL_SECRET')] + (accountingEnabled($db) ? ['accounting' => accountingState($db)] : []);
}

function measure($raw, string $field = '數量'): float {
    if (!is_numeric($raw) || !is_finite((float)$raw) || $raw < .001 || $raw > 999999
        || abs((float)$raw - round((float)$raw, 3)) > .00000001) {
        throw new DomainException($field . '必須介於 0.001 到 999999，最多三位小數。');
    }
    return (float)$raw;
}

// 固定重量的箱裝、袋裝商品只能以整箱、整袋計數。
function requireWholeUnits(array $product, float $quantity, string $field = '數量'): void {
    if (($product['conversion_mode'] ?? '') === 'fixed'
        && in_array($product['source_unit'] ?? '', ['箱', '袋'], true)
        && floor($quantity) != $quantity) {
        throw new DomainException(sprintf('%s必須是整數：這個商品以整%s計算，不能輸入 %s %s。',
            $field, $product['source_unit'], rtrim(rtrim(sprintf('%.3f', $quantity), '0'), '.'), $product['source_unit']));
    }
}

function evidence(array $input): array {
    $lot = trim(is_string($input['lot'] ?? null) ? $input['lot'] : '');
    $operator = trim(is_string($input['operator'] ?? null) ? $input['operator'] : '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $lot)
        || $operator === '' || mb_strlen($operator) > 80) {
        throw new DomainException('請填寫批次（英數、連字號或底線）與確認人。');
    }
    $encoded = $input['photo'] ?? '';
    $photo = is_string($encoded) && strlen($encoded) <= 2796204 ? base64_decode($encoded, true) : false;
    $image = $photo ? @getimagesizefromstring($photo) : false;
    $mime = $image['mime'] ?? '';
    if (!$photo || strlen($photo) > 2097152 || !in_array($mime, ['image/jpeg','image/png'], true)) {
        throw new DomainException('請上傳有效的 JPEG 或 PNG 商品照片，最大 2 MB。');
    }
    return [$lot, $operator, $mime, $photo];
}

function postReceipt(PDO $db, array $input): void {
    $id = $input['receipt_id'] ?? '';
    if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/D', $id)) {
        throw new DomainException('進貨識別碼無效。');
    }
    $digest = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $existing = $db->prepare("SELECT request_digest FROM receipts WHERE receipt_id = ?");
    $existing->execute([$id]);
    $previous = $existing->fetchColumn();
    if ($previous !== false) {
        if (!hash_equals($previous, $digest)) throw new DomainException('這個入庫編號已使用，請重新核對。');
        return;
    }
    $sku = $input['sku'] ?? '';
    $barcode = $input['barcode'] ?? '';
    if (!is_string($sku) || !is_string($barcode)) throw new DomainException('請掃描商品條碼。');
    $stmt = $db->prepare("SELECT barcode, source_unit, conversion_mode, kg_per_unit, on_hand_kg FROM products WHERE sku_id = ?");
    $stmt->execute([$sku]);
    $product = $stmt->fetch();
    if (!$product || $product['barcode'] !== $barcode) throw new DomainException('條碼與選取的商品規格不符。');
    $quantity = measure($input['quantity'] ?? null, '實收數量');
    requireWholeUnits($product, $quantity, '實收數量');
    $weight = $product['conversion_mode'] === 'actual_weight'
        ? measure($input['weight'] ?? null) : round($quantity * (float)$product['kg_per_unit'], 3);
    if ($weight < .001 || (float)$product['on_hand_kg'] + $weight > 999999999.999) {
        throw new DomainException('換算後的庫存重量超出範圍。');
    }
    [$lot, $operator, $mime, $photo] = evidence($input);
    $db->prepare("INSERT INTO receipts
        (receipt_id,sku_id,lot_reference,quantity,quantity_kg,operator_name,photo_mime,photo,request_digest)
        VALUES (?,?,?,?,?,?,?,?,?)")->execute([$id,$sku,$lot,$quantity,$weight,$operator,$mime,$photo,$digest]);
    $db->prepare("UPDATE products SET on_hand_kg = on_hand_kg + ? WHERE sku_id = ?")->execute([$weight,$sku]);
    if (accountingEnabled($db)) accountingPostReceipt($db, $id, $input, $digest);
}

/**
 * 整單出貨：每個品項各自核對條碼、批號、實出數量（實秤品項另核對重量），全部通過才一次寫入並把訂單改成已出貨。
 * 請求帶 lines：[{line_no, barcode, lot, quantity, weight}]；單品項訂單也接受舊格式（barcode／lot／quantity／weight 放在最外層）。
 * 照片與確認人整單共用一份。呼叫前要先 shipmentLinesReady($db, true)（在交易外）。
 */
function postShipment(PDO $db, string $orderId, array $input): void {
    $accounting = accountingEnabled($db);
    if ($accounting && accountingShipmentReplay($db, $orderId, $input)) return;
    $stmt = $db->prepare("SELECT o.status, l.line_no, l.sku_id, l.quantity, l.quantity_kg, p.name, p.specification,
        p.barcode, p.source_unit, p.conversion_mode, a.available_kg FROM orders o JOIN order_lines l USING(order_id)
        JOIN products p USING(sku_id) JOIN inventory_availability a USING(sku_id)
        WHERE o.order_id = ? ORDER BY l.line_no");
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll();
    if (!$items || $items[0]['status'] !== 'reserved') {
        throw new DomainException('只可確認尚未出貨的已預留訂單。');
    }
    $given = $input['lines'] ?? null;
    if ($given === null) {
        if (count($items) !== 1) {
            throw new DomainException(sprintf('這張訂單有 %d 個品項，請每個品項都核對條碼、批次與實出數量後整單出貨。', count($items)));
        }
        $given = [['line_no' => (int)$items[0]['line_no']] + array_intersect_key($input,
            array_flip(['barcode', 'lot', 'quantity', 'weight']))];
    }
    if (!is_array($given) || !array_is_list($given)) throw new DomainException('出貨明細格式錯誤，請重新讀取後再試。');
    $byLine = [];
    foreach ($given as $row) {
        $lineNo = is_array($row) && is_int($row['line_no'] ?? null) ? $row['line_no'] : null;
        if ($lineNo === null || isset($byLine[$lineNo])) throw new DomainException('出貨明細格式錯誤，請重新讀取後再試。');
        $byLine[$lineNo] = $row;
    }
    $multi = count($items) > 1;
    $shipped = [];
    foreach ($items as $index => $item) {
        $label = $multi ? sprintf('第 %d 項 %s（%s）：', $index + 1, $item['name'], $item['specification']) : '';
        $row = $byLine[(int)$item['line_no']] ?? null;
        unset($byLine[(int)$item['line_no']]);
        if ($row === null) {
            throw new DomainException($label . '還沒核對這個品項。整單出貨要每個品項都掃描標籤、填批次與實出數量。');
        }
        if (($row['barcode'] ?? null) !== $item['barcode']) {
            throw new DomainException($label . '條碼與訂單規格不符。');
        }
        $shipQuantity = measure($row['quantity'] ?? null, $label . '實出數量');
        requireWholeUnits($item, $shipQuantity, $label . '實出數量');
        if ($shipQuantity !== (float)$item['quantity']) {
            throw new DomainException($label . '實出數量與預留訂單不符。');
        }
        if ($item['conversion_mode'] === 'actual_weight'
            && measure($row['weight'] ?? null, $label . '實秤重量') !== (float)$item['quantity_kg']) {
            throw new DomainException($label . '實秤重量與預留訂單不符。');
        }
        $lot = trim(is_string($row['lot'] ?? null) ? $row['lot'] : '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $lot)) {
            throw new DomainException($label . '請填寫批次（英數、連字號或底線）。');
        }
        if ((float)$item['available_kg'] < 0) throw new DomainException($label . '目前庫存低於總預留，請先複核。');
        $shipped[] = $item + ['lot' => $lot];
    }
    if ($byLine) throw new DomainException('出貨明細和訂單品項對不上，請重新讀取後再試。');
    [, $operator, $mime, $photo] = evidence(['lot' => $shipped[0]['lot']] + $input);
    // 舊預留單沒有價格快照：出貨時依價目表自動鎖定（已有快照不動）。
    if ($accounting) accountingEnsureDefaultPrices($db, $orderId, ACCOUNTING_DEFAULT_OPERATOR . '（出貨自動）',
        '出貨時尚無價格快照，依價目表預設價格鎖定（未改價）');
    $first = $shipped[0];
    // shipments 的品項欄位記第 1 項（舊版畫面相容），完整明細在 shipment_lines。
    $db->prepare("INSERT INTO shipments
        (order_id, sku_id, lot_reference, quantity, quantity_kg, operator_name, photo_mime, photo)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$orderId, $first['sku_id'], $first['lot'], $first['quantity'], $first['quantity_kg'], $operator, $mime, $photo]);
    $line = $db->prepare("INSERT INTO shipment_lines (order_id, line_no, sku_id, lot_reference, quantity, quantity_kg)
        VALUES (?, ?, ?, ?, ?, ?)");
    $stock = $db->prepare("UPDATE products SET on_hand_kg = on_hand_kg - ? WHERE sku_id = ?");
    foreach ($shipped as $item) {
        $line->execute([$orderId, $item['line_no'], $item['sku_id'], $item['lot'], $item['quantity'], $item['quantity_kg']]);
        $stock->execute([$item['quantity_kg'], $item['sku_id']]);
    }
    $db->prepare("UPDATE orders SET status = 'shipped' WHERE order_id = ?")->execute([$orderId]);
    if ($accounting) accountingPostShipment($db, $orderId, $input);
}

try {
    if (!isLocalWorkbenchRequest()) {
        http_response_code(403);
        $hosts = array_filter(array_map('trim', explode(',', (string)getenv('OO_FARM_LOCAL_HOST'))));
        $url = 'http://' . ($hosts ? reset($hosts) : '127.0.0.1');
        echo json_encode(['error' => '請用 ' . $url . ' 開啟農產工作台。'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    $db = connectFarmDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['receipt_photo'])) {
            $stmt = $db->prepare("SELECT photo, photo_mime FROM receipts WHERE receipt_id = ?");
            $stmt->execute([is_string($_GET['receipt_photo']) ? $_GET['receipt_photo'] : '']);
            $photo = $stmt->fetch();
            if (!$photo) { http_response_code(404); exit; }
            header('Content-Type: ' . $photo['photo_mime']);
            header('X-Content-Type-Options: nosniff');
            echo $photo['photo'];
            exit;
        }
        if (isset($_GET['shipment_photo'])) {
            $stmt = $db->prepare("SELECT photo, photo_mime FROM shipments WHERE order_id = ?");
            $stmt->execute([is_string($_GET['shipment_photo']) ? $_GET['shipment_photo'] : '']);
            $photo = $stmt->fetch();
            if (!$photo) { http_response_code(404); exit; }
            header('Content-Type: ' . $photo['photo_mime']);
            header('X-Content-Type-Options: nosniff');
            echo $photo['photo'];
            exit;
        }
        if (isset($_GET['sales_report'])) {
            // 月銷售報表（lib/customer-master.php）：?sales_report=YYYY-MM[&reserved=1][&format=csv]
            $report = salesReport($db, is_string($_GET['sales_report']) ? $_GET['sales_report'] : '', ($_GET['reserved'] ?? '') === '1');
            if (($_GET['format'] ?? '') === 'csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="sales-' . $report['month'] . '.csv"');
                echo salesReportCsv($report);
                exit;
            }
            echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (isset($_GET['order_lookup'])) {
            // 用訂單編號查單：新號、舊號（已推播的舊編號、舊內部單號 ORD-…）、來源編號都可以。
            $found = orderNumberLookup($db, is_string($_GET['order_lookup']) ? $_GET['order_lookup'] : '');
            if (!$found) {
                http_response_code(404);
                echo json_encode(['error' => '找不到這個訂單編號。'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            echo json_encode(['order' => $found], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(state($db), JSON_THROW_ON_ERROR);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        http_response_code(415);
        echo '{"error":"請使用 JSON 請求。"}';
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        throw new DomainException('請求格式錯誤：請傳送 JSON 物件。');
    }
    if (in_array($input['action'] ?? '', ['accounting-price','accounting-confirm-reserved'], true)) {
        if (!accountingEnabled($db)) throw new DomainException('此站未開放帳務。');
        $db->beginTransaction();
        lockWorkbenchInventory($db);
        if ($input['action'] === 'accounting-price') {
            accountingSaveDefault($db,$input);
        } else {
            $orderId = accountingText($input['order_id'] ?? null,40,'訂單編號');
            $existing = accountingLatest($db,$orderId);
            accountingLockPrices($db,$orderId,$input['pricing'] ?? null,false,$existing === false);
        }
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    // 傳真訂單的出貨走這裡（與 LINE／電話同一套整單出貨核對）；預留、取消在傳真訂單詳情，修改回到傳真核對重新送出。
    $faxShipment = ($input['action'] ?? '') === 'ship' && is_string($input['source'] ?? null)
        && preg_match('/^SRC-FAX-[a-f0-9]{24}$/D', $input['source'])
        && !array_key_exists('source_id', $input) && !array_key_exists('order_id', $input);
    foreach (['source', 'source_id', 'order_id'] as $orderField) {
        if (!$faxShipment && is_string($input[$orderField] ?? null) && preg_match('/^(?:ORD-)?SRC-FAX-/i', $input[$orderField])) {
            throw new DomainException('傳真訂單請從傳真訂單詳情操作整單預留或取消；修改請回到傳真核對保存新版本後重新送出。');
        }
    }
    if ($faxShipment) {
        shipmentLinesReady($db, true);
        $db->beginTransaction();
        lockWorkbenchInventory($db);
        $channel = $db->prepare("SELECT channel FROM orders WHERE order_id = ?");
        $channel->execute(['ORD-' . $input['source']]);
        if ($channel->fetchColumn() !== 'FAX') throw new DomainException('找不到這張傳真訂單。請按「重新讀取」後再試。');
        postShipment($db, 'ORD-' . $input['source'], $input);
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (($input['action'] ?? '') === 'receive') {
        $db->beginTransaction();
        lockWorkbenchInventory($db);
        postReceipt($db, $input);
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (in_array($input['action'] ?? '', ['filter_keep', 'filter_keywords'], true)) {
        // 「已過濾」：放回待辦，或修改過濾關鍵字。
        inboxFilterTablesReady($db, true);
        $db->beginTransaction();
        if ($input['action'] === 'filter_keep') {
            $source = $input['source'] ?? '';
            if (!is_string($source) || !preg_match('/^SRC-(?:LINE-[a-f0-9]{26}|PHONE-[a-f0-9]{24})$/D', $source)) {
                throw new DomainException('找不到這筆訊息。請重新讀取。');
            }
            $db->prepare("INSERT IGNORE INTO inbox_filter_keep (source_id) VALUES (?)")->execute([$source]);
        } else {
            inboxFilterSaveKeywords($db, $input['keywords'] ?? null);
        }
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (in_array($input['action'] ?? '', ['draft_split', 'draft_unsplit', 'draft_window', 'address', 'payment_terms', 'bank_account'], true)) {
        // 第二階段：草稿拆開／合併時間、客戶送貨地址、付款條件、我方收款帳戶（建表在交易外）。
        orderDraftsReady($db, true);
        $db->beginTransaction();
        $action = $input['action'];
        if ($action === 'draft_split' || $action === 'draft_unsplit') {
            $source = $input['source'] ?? '';
            if (!is_string($source) || !preg_match('/^SRC-LINE-[a-f0-9]{26}$/D', $source)) throw new DomainException('找不到這則訊息。請重新讀取。');
            $db->prepare($action === 'draft_split' ? 'INSERT IGNORE INTO line_draft_splits (source_id) VALUES (?)'
                : 'DELETE FROM line_draft_splits WHERE source_id = ?')->execute([$source]);
        } elseif ($action === 'draft_window') {
            orderDraftSaveWindow($db, $input['minutes'] ?? null);
        } elseif ($action === 'address') {
            customerAddressSave($db, $input);
        } elseif ($action === 'payment_terms') {
            paymentTermsSave($db, $input);
        } else {
            bankAccountSave($db, $input);
        }
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (($input['action'] ?? '') === 'restore') {
        // 垃圾桶「復原」：清掉刪除標記，回到接單待辦。
        $source = $input['source'] ?? '';
        $db->beginTransaction();
        if (is_string($source) && preg_match('/^SRC-DEMO-0[1-5]$/D', $source)) {
            demoDismissed($db);
            $done = $db->prepare("DELETE FROM demo_dismissed WHERE source_id = ?");
        } elseif (is_string($source) && preg_match('/^SRC-LINE-[a-f0-9]{26}$/D', $source)) {
            $done = $db->prepare("UPDATE line_inbox SET dismissed_at = NULL WHERE source_id = ? AND dismissed_at IS NOT NULL");
        } elseif (is_string($source) && preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $source)) {
            $done = $db->prepare("UPDATE phone_inbox SET dismissed_at = NULL WHERE source_id = ? AND dismissed_at IS NOT NULL");
        } else {
            throw new DomainException('找不到要復原的訂單。請重新讀取。');
        }
        try {
            $done->execute([$source]);
        } catch (PDOException $e) {
            throw new DomainException('垃圾桶裡沒有這筆訂單。請重新讀取。');
        }
        if (!$done->rowCount()) throw new DomainException('垃圾桶裡沒有這筆訂單，可能已經復原了。請重新讀取。');
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (($input['action'] ?? '') === 'dismiss') {
        // 從接單待辦刪除一筆 LINE／電話來源：只標記 dismissed_at，原始資料保留。
        $source = $input['source'] ?? '';
        $isLine = is_string($source) && preg_match('/^SRC-LINE-[a-f0-9]{26}$/D', $source);
        $isPhone = is_string($source) && preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $source);
        $isDemo = is_string($source) && preg_match('/^SRC-DEMO-0[1-5]$/D', $source);
        if ($isDemo) {
            demoDismissed($db, true);
            $db->beginTransaction();
            // 電話改單（DEMO-02）沒有自己的訂單，直接刪；其他示範單已預留／出貨就擋。
            if ($source !== 'SRC-DEMO-02') {
                $status = $db->prepare("SELECT status FROM orders WHERE order_id = ? FOR UPDATE");
                $status->execute(['ORD-' . $source]);
                $status = $status->fetchColumn();
                if ($status === 'reserved') throw new DomainException('這筆訂單已預留庫存，不能直接刪除。請先按「取消訂單」釋放預留，再刪除。');
                if ($status === 'shipped') throw new DomainException('這筆訂單已出貨，不能刪除。');
            }
            $db->prepare("INSERT IGNORE INTO demo_dismissed (source_id, dismissed_at) VALUES (?, NOW())")->execute([$source]);
            $snapshot = state($db);
            $db->commit();
            echo json_encode($snapshot, JSON_THROW_ON_ERROR);
            exit;
        }
        if (!$isLine && !$isPhone) throw new DomainException('這筆待辦不能刪除（傳真請用傳真訂單的取消功能）。');
        inboxDismissReady($db, true);
        $db->beginTransaction();
        $table = $isLine ? 'line_inbox' : 'phone_inbox';
        $find = $db->prepare("SELECT dismissed_at FROM $table WHERE source_id = ? FOR UPDATE");
        $find->execute([$source]);
        $row = $find->fetch();
        if (!$row) throw new DomainException('找不到這筆接單來源。請重新讀取待辦。');
        $status = $db->prepare("SELECT status FROM orders WHERE order_id = ?");
        $status->execute(['ORD-' . $source]);
        $status = $status->fetchColumn();
        if ($status === 'reserved') throw new DomainException('這筆訂單已預留庫存，不能直接刪除。請先按「取消訂單」釋放預留，再刪除。');
        if ($status === 'shipped') throw new DomainException('這筆訂單已出貨，不能刪除。');
        if ($row['dismissed_at'] === null) {
            $db->prepare("UPDATE $table SET dismissed_at = NOW() WHERE source_id = ?")->execute([$source]);
        }
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (($input['action'] ?? '') === 'line_broadcast_invite') {
        // 「群發邀請綁定」：用 LINE broadcast 發給所有好友（lib/line-broadcast.php；建表、10 分鐘防重複、錯誤翻譯）。
        lineBroadcastSend($db, is_string($input['message'] ?? null) ? $input['message'] : '');
        echo json_encode(state($db), JSON_THROW_ON_ERROR);
        exit;
    }
    if (in_array($input['action'] ?? '', ['line_link', 'line_unlink'], true)) {
        // 「LINE 帳號綁定」：指定／更新或解除某個 LINE 帳號（sender_code）對應的客戶。
        $sender = $input['sender_code'] ?? '';
        if (!is_string($sender) || !preg_match('/^[a-f0-9]{12}$/D', $sender)) {
            throw new DomainException('LINE 聯絡代碼無效。請重新讀取。');
        }
        lineCustomerTablesReady($db, true);
        $db->beginTransaction();
        if ($input['action'] === 'line_link') {
            lineCustomerSetLink($db, $sender, is_string($input['customer_id'] ?? null) ? $input['customer_id'] : '');
        } else {
            lineCustomerUnlink($db, $sender);
        }
        $snapshot = state($db);
        $db->commit();
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if (($input['action'] ?? '') === 'retry-order-notification') {
        $source = $input['source'] ?? '';
        if (!is_string($source) || !preg_match('/^SRC-(LINE|PHONE)-[a-f0-9]+$/D', $source)) throw new DomainException('無效的訂單來源。');
        orderNotifyReady($db, true);
        orderNotifySend($db, $source);
        echo json_encode(state($db), JSON_THROW_ON_ERROR);
        exit;
    }
    $source = $input['source'] ?? '';
    $contexts = [
        'SRC-DEMO-01' => ['SRC-DEMO-01', 'C01', 'LINE'],
        'SRC-DEMO-02' => ['SRC-DEMO-01', 'C01', 'PHONE'],
        'SRC-DEMO-03' => ['SRC-DEMO-03', 'C02', 'FAX'],
        'SRC-DEMO-04' => ['SRC-DEMO-04', 'C02', 'LINE'],
        'SRC-DEMO-05' => ['SRC-DEMO-05', 'C02', 'LINE'],
    ];
    $action = $input['action'] ?? '';
    $isLine = is_string($source) && preg_match('/^SRC-LINE-[a-f0-9]{26}$/D', $source);
    $isPhone = is_string($source) && preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $source);
    if (!is_string($source) || (!$isLine && !$isPhone && !isset($contexts[$source]))
        || !in_array($action, ['reserve','cancel','ship'], true)) {
        throw new DomainException('找不到訂單來源或操作。請按「重新讀取」後再試。');
    }
    // LINE／LINE 語音的單預留時會記住客戶；對應表要在交易外先建好（CREATE TABLE 會隱含 commit）。
    if ($action === 'reserve' && ($isLine || $isPhone)) lineCustomerTablesReady($db, true);
    if ($action === 'ship') shipmentLinesReady($db, true);
    if ($action === 'reserve' && ($isLine || $isPhone)) orderNotifyReady($db, true);
    if ($action === 'reserve') orderDraftsReady($db, true);
    $db->beginTransaction();
    lockWorkbenchInventory($db);
    $receivedDate = '2026-11-30';
    if ($isLine || $isPhone) {
        $find = $db->prepare($isLine
            ? "SELECT received_at, unsent_at FROM line_inbox WHERE source_id = ? FOR UPDATE"
            : "SELECT call_date AS received_at, NULL AS unsent_at FROM phone_inbox WHERE source_id = ? FOR UPDATE");
        $find->execute([$source]);
        $message = $find->fetch();
        if (!$message) throw new DomainException('找不到這筆接單來源。請重新讀取待辦。');
        $id = $source;
        $channel = $isLine ? 'LINE' : 'PHONE';
        $customer = $input['customer_id'] ?? '';
        $receivedDate = substr($message['received_at'], 0, 10);
        if ($action === 'reserve') {
            if ($message['unsent_at']) throw new DomainException('客戶已收回這則 LINE 訊息，無法新增或修改預留。');
            $findCustomer = $db->prepare("SELECT customer_id FROM customers WHERE customer_id = ?");
            $findCustomer->execute([is_string($customer) ? $customer : '']);
            $customer = $findCustomer->fetchColumn();
            if (!$customer) throw new DomainException('請先選擇這筆需求對應的客戶。');
        }
    } else {
        [$id, $customer, $channel] = $contexts[$source];
    }
    $orderId = 'ORD-' . $id;
    if ($action === 'ship') {
        postShipment($db, $orderId, $input);
    } elseif ($action === 'cancel') {
        $cancel = $db->prepare("UPDATE orders SET status = 'cancelled' WHERE order_id = ? AND status = 'reserved'");
        $cancel->execute([$orderId]);
        if (!$cancel->rowCount()) throw new DomainException('這筆訂單已沒有可取消的預留。請重新讀取並核對狀態。');
    } else {
        $stmt = $db->prepare("SELECT status FROM orders WHERE order_id = ?");
        $stmt->execute([$orderId]);
        $status = $stmt->fetchColumn();
        if ($status === 'shipped') throw new DomainException('這筆訂單已完成出貨，無法再新增或修改預留。請按「重新讀取」查看最新狀態。');
        if ($source === 'SRC-DEMO-02') {
            if ($status !== 'reserved') throw new DomainException('這是語音改單，原 LINE 訂單目前沒有有效預留。請先回到原 LINE 訂單確認並預留，再提交這筆改單。');
        }
        $date = $input['date'] ?? '';
        $parsed = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('缺少有效的交貨日期。請選擇年月日，並確認該日期存在。');
        }
        $latest = (new DateTimeImmutable($receivedDate))->modify('+1 year')->format('Y-m-d');
        if ($date < $receivedDate || $date > $latest) {
            throw new DomainException(sprintf('交貨日期必須介於接單日 %s 到 %s 之間。', $receivedDate, $latest));
        }
        // 多品項：lines = [{sku, quantity, weight}]；舊的單品項請求（最外層 sku／quantity／weight）照舊接受。
        $rawLines = $input['lines'] ?? [['sku' => $input['sku'] ?? '', 'quantity' => $input['quantity'] ?? null,
            'weight' => $input['weight'] ?? null]];
        if (!is_array($rawLines) || !array_is_list($rawLines) || !$rawLines) {
            throw new DomainException('這筆訂單沒有任何品項。請至少選擇一個商品並填寫數量。');
        }
        if (count($rawLines) > 30) throw new DomainException('一張訂單最多 30 個品項，請分成兩張訂單。');
        $findProduct = $db->prepare("SELECT name, specification, source_unit, conversion_mode, kg_per_unit, on_hand_kg FROM products WHERE sku_id = ?");
        // 庫存＝現有量扣掉其他訂單的預留（本單原本的預留可以沿用）。
        $findHeld = $db->prepare("SELECT COALESCE(SUM(l.quantity_kg),0) FROM order_lines l JOIN orders o USING(order_id)
            WHERE l.sku_id = ? AND o.status = 'reserved' AND o.order_id <> ?");
        $lines = [];
        $seen = [];
        foreach ($rawLines as $index => $raw) {
            $label = count($rawLines) > 1 ? sprintf('第 %d 項：', $index + 1) : '';
            if (!is_array($raw)) throw new DomainException($label . '品項格式錯誤，請重新讀取後再試。');
            $sku = $raw['sku'] ?? '';
            if (!is_string($sku) || $sku === '') throw new DomainException($label . '這筆訂單尚未指定商品與包裝規格。請先選擇完整品項。');
            $quantity = measure($raw['quantity'] ?? null, $label . '訂購數量');
            $findProduct->execute([$sku]);
            $p = $findProduct->fetch();
            if (!$p) throw new DomainException($label . '這個商品規格已不在目錄中。請按「重新讀取」，再選擇正確的商品與包裝。');
            if (isset($seen[$sku])) {
                throw new DomainException(sprintf('第 %d 項和第 %d 項是同一個商品（%s · %s），請合併成一列。',
                    $seen[$sku] + 1, $index + 1, $p['name'], $p['specification']));
            }
            $seen[$sku] = $index;
            requireWholeUnits($p, $quantity, $label . '訂購數量');
            $weight = $p['conversion_mode'] === 'actual_weight'
                ? measure($raw['weight'] ?? null, $label . '實秤總重量（kg）') : round($quantity * (float)$p['kg_per_unit'], 3);
            if ($weight < .001) throw new DomainException($label . '訂購數量依商品規格換算後小於 0.001 kg。請核對數量與包裝規格。');
            $findHeld->execute([$sku, $orderId]);
            $held = (float)$findHeld->fetchColumn();
            $available = max(0, round((float)$p['on_hand_kg'] - $held, 3));
            if ($weight > $available) {
                $remaining = sprintf('%.3f kg', $available);
                $gramsPerUnit = (int)round((float)$p['kg_per_unit'] * 1000);
                if ($p['conversion_mode'] === 'fixed' && $gramsPerUnit > 0
                    && in_array($p['source_unit'], ['箱', '袋'], true)) {
                    $whole = intdiv((int)round($available * 1000), $gramsPerUnit);
                    $remaining = sprintf('%d %s（%.3f kg）', $whole, $p['source_unit'], $available);
                }
                throw new DomainException($label . sprintf(
                    '庫存不足：%s（%s）需要 %.3f %s，共 %.3f kg。目前現有 %.3f kg，其他訂單已預留 %.3f kg，剩餘可供本單 %s，還缺 %.3f kg。請調整數量或確認補貨後再試。',
                    $p['name'], $p['specification'], $quantity, $p['source_unit'], $weight,
                    (float)$p['on_hand_kg'], $held, $remaining, $weight - $available
                ));
            }
            $lines[] = [$sku, $quantity, $weight];
        }
        $db->prepare("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
            VALUES (?, ?, ?, ?, ?, 'reserved', ?)
            ON DUPLICATE KEY UPDATE status = 'reserved', delivery_date = VALUES(delivery_date),
                channel = VALUES(channel), customer_id = VALUES(customer_id)")
            ->execute([$orderId, $id, $customer, $channel, $receivedDate, $date]);
        // 整單覆寫明細：先刪再依序寫入（避免換列時撞到 UNIQUE(order_id, sku_id)，也刪掉多出來的舊列）。
        $db->prepare("DELETE FROM order_lines WHERE order_id = ?")->execute([$orderId]);
        $insertLine = $db->prepare("INSERT INTO order_lines (order_id, line_no, sku_id, quantity, quantity_kg) VALUES (?, ?, ?, ?, ?)");
        foreach ($lines as $index => [$sku, $quantity, $weight]) {
            $insertLine->execute([$orderId, $index + 1, $sku, $quantity, $weight]);
        }
        // 送貨地址：選的地址／手動輸入／客戶預設地址（lib/customer-master.php），文字另存快照。
        [$addressId, $addressText] = orderDeliveryAddress($db, $customer, $input);
        $db->prepare("UPDATE orders SET delivery_address_id = ?, delivery_address = ? WHERE order_id = ?")
            ->execute([$addressId, $addressText, $orderId]);
        // 合併成這筆的其他 LINE 訊息（同一位客戶連續傳的）
        if ($isLine) orderDraftRememberMembers($db, $source, $input['merged_sources'] ?? null);
        if (accountingEnabled($db)) accountingLockPrices($db, $orderId, $input['pricing'] ?? null, $status !== 'reserved');
    }
    // 這個 LINE 帳號還沒有對應客戶就記住（已有對應不覆蓋，前端會提示是否更新）。
    if ($action === 'reserve' && ($isLine || $isPhone)) lineCustomerRemember($db, $source, $customer);
    if ($action === 'reserve' && ($isLine || $isPhone)) orderNotifyQueue($db, $source);
    $snapshot = state($db);
    $db->commit();
    // External I/O is strictly post-commit; failure must never turn a saved reservation into HTTP 500.
    if ($action === 'reserve' && ($isLine || $isPhone)) {
        try {
            orderNotifySend($db, $source);
            $snapshot = state($db);
        } catch (Throwable $notifyError) { error_log('Order saved; notification unavailable'); }
    }
    echo json_encode($snapshot, JSON_THROW_ON_ERROR);
} catch (DomainException | JsonException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log($e->getMessage());
    http_response_code(500);
    echo '{"error":"資料庫暫時無法存取。"}';
}
