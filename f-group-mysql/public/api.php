<?php
declare(strict_types=1);
require_once __DIR__ . '/workbench-bootstrap.php';
require_once __DIR__ . '/voice-order-fields.php';
require_once dirname(__DIR__) . '/lib/line-customer.php';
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

function state(PDO $db): array {
    $dismissReady = inboxDismissReady($db);
    $products = $db->query("SELECT p.sku_id, p.name, p.category, p.specification AS spec,
        p.barcode, p.source_unit, p.conversion_mode AS mode, p.kg_per_unit AS factor,
        a.on_hand_kg, a.reserved_kg FROM products p JOIN inventory_availability a USING(sku_id)
        ORDER BY p.sku_id")->fetchAll();
    $orders = $db->query("SELECT o.source_id AS id, l.sku_id AS sku, l.quantity,
        l.quantity_kg, o.delivery_date AS date, o.channel, o.status
        FROM orders o JOIN order_lines l USING(order_id)
        WHERE o.status IN ('reserved','shipped','cancelled')
        AND (o.source_id LIKE 'SRC-DEMO-%' OR o.source_id LIKE 'SRC-LINE-%' OR o.source_id LIKE 'SRC-PHONE-%')")->fetchAll();
    $shipments = $db->query("SELECT s.order_id, s.sku_id, s.lot_reference, s.quantity, s.quantity_kg,
        s.operator_name, s.shipped_at FROM shipments s ORDER BY s.shipped_at DESC")->fetchAll();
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
                'conversion_mode' => $p['mode'], 'kg_per_unit' => $p['factor']], $products));
        $source['customer_id'] ??= $fields['customer_id'];
        if (empty($source['sku'])) {
            $source['sku'] = $fields['sku_id'];
            $source['quantity'] = $fields['quantity'];
            $source['source_unit'] = $fields['source_unit'];
            $source['weight'] = $fields['weight_kg'];
            $source['review_note'] = $fields['review_note'];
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
        'line_broadcast' => lineBroadcastState($db),
        'dismissed_demo' => demoDismissed($db),
        'trash' => array_merge(inboxTrash($db, $dismissReady), demoTrash($db)),
        'line_ready' => (bool)getenv('OO_FARM_LINE_CHANNEL_SECRET')];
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
}

function postShipment(PDO $db, string $orderId, array $input): void {
    $stmt = $db->prepare("SELECT o.status, l.sku_id, l.quantity, l.quantity_kg, p.barcode,
        p.source_unit, p.conversion_mode, a.available_kg FROM orders o JOIN order_lines l USING(order_id)
        JOIN products p USING(sku_id) JOIN inventory_availability a USING(sku_id)
        WHERE o.order_id = ?");
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll();
    if (count($items) !== 1 || $items[0]['status'] !== 'reserved') {
        throw new DomainException('只可確認尚未出貨的單品項預留訂單。');
    }
    $item = $items[0];
    if (($input['barcode'] ?? null) !== $item['barcode']) {
        throw new DomainException('條碼與訂單規格不符。');
    }
    $shipQuantity = measure($input['quantity'] ?? null, '實出數量');
    requireWholeUnits($item, $shipQuantity, '實出數量');
    if ($shipQuantity !== (float)$item['quantity']) {
        throw new DomainException('實出數量與預留訂單不符。');
    }
    if ($item['conversion_mode'] === 'actual_weight'
        && measure($input['weight'] ?? null) !== (float)$item['quantity_kg']) {
        throw new DomainException('實秤重量與預留訂單不符。');
    }
    if ((float)$item['available_kg'] < 0) throw new DomainException('目前庫存低於總預留，請先複核。');
    [$lot, $operator, $mime, $photo] = evidence($input);
    $db->prepare("INSERT INTO shipments
        (order_id, sku_id, lot_reference, quantity, quantity_kg, operator_name, photo_mime, photo)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$orderId, $item['sku_id'], $lot, $item['quantity'], $item['quantity_kg'], $operator, $mime, $photo]);
    $db->prepare("UPDATE products SET on_hand_kg = on_hand_kg - ? WHERE sku_id = ?")
        ->execute([$item['quantity_kg'], $item['sku_id']]);
    $db->prepare("UPDATE orders SET status = 'shipped' WHERE order_id = ?")->execute([$orderId]);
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
    // 傳真訂單只開放單品項出貨走這裡（與 LINE／電話同一套出貨核對）；預留、取消在傳真訂單詳情，修改回到傳真核對重新送出。
    $faxShipment = ($input['action'] ?? '') === 'ship' && is_string($input['source'] ?? null)
        && preg_match('/^SRC-FAX-[a-f0-9]{24}$/D', $input['source'])
        && !array_key_exists('source_id', $input) && !array_key_exists('order_id', $input);
    foreach (['source', 'source_id', 'order_id'] as $orderField) {
        if (!$faxShipment && is_string($input[$orderField] ?? null) && preg_match('/^(?:ORD-)?SRC-FAX-/i', $input[$orderField])) {
            throw new DomainException('傳真訂單請從傳真訂單詳情操作整單預留或取消；修改請回到傳真核對保存新版本後重新送出。');
        }
    }
    if ($faxShipment) {
        $db->beginTransaction();
        lockWorkbenchInventory($db);
        $channel = $db->prepare("SELECT channel FROM orders WHERE order_id = ?");
        $channel->execute(['ORD-' . $input['source']]);
        if ($channel->fetchColumn() !== 'FAX') throw new DomainException('找不到這張傳真訂單。請按「重新讀取」後再試。');
        $lines = $db->prepare("SELECT COUNT(*) FROM order_lines WHERE order_id = ?");
        $lines->execute(['ORD-' . $input['source']]);
        if ((int)$lines->fetchColumn() !== 1) {
            throw new DomainException('多品項傳真訂單的出貨尚未開放（出貨紀錄目前一單只記一個品項）。');
        }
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
            if ($status !== 'reserved') throw new DomainException('這是電話改單，原 LINE 訂單目前沒有有效預留。請先回到原 LINE 訂單確認並預留，再提交這筆改單。');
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
        $quantity = measure($input['quantity'] ?? null, '訂購數量');
        $sku = $input['sku'] ?? '';
        if (!is_string($sku) || $sku === '') throw new DomainException('這筆訂單尚未指定商品與包裝規格。請先選擇完整品項。');
        $stmt = $db->prepare("SELECT name, specification, source_unit, conversion_mode, kg_per_unit, on_hand_kg FROM products WHERE sku_id = ?");
        $stmt->execute([$sku]);
        $p = $stmt->fetch();
        if (!$p) throw new DomainException('這個商品規格已不在目錄中。請按「重新讀取」，再選擇正確的商品與包裝。');
        requireWholeUnits($p, $quantity, '訂購數量');
        $weight = $p['conversion_mode'] === 'actual_weight'
            ? measure($input['weight'] ?? null, '實秤總重量（kg）') : round($quantity * (float)$p['kg_per_unit'], 3);
        if ($weight < .001) throw new DomainException('訂購數量依商品規格換算後小於 0.001 kg。請核對數量與包裝規格。');
        $stmt = $db->prepare("SELECT COALESCE(SUM(l.quantity_kg),0) FROM order_lines l JOIN orders o USING(order_id)
            WHERE l.sku_id = ? AND o.status = 'reserved' AND o.order_id <> ?");
        $stmt->execute([$sku, $orderId]);
        $held = (float)$stmt->fetchColumn();
        $available = max(0, round((float)$p['on_hand_kg'] - $held, 3));
        if ($weight > $available) {
            $remaining = sprintf('%.3f kg', $available);
            $gramsPerUnit = (int)round((float)$p['kg_per_unit'] * 1000);
            if ($p['conversion_mode'] === 'fixed' && $gramsPerUnit > 0
                && in_array($p['source_unit'], ['箱', '袋'], true)) {
                $whole = intdiv((int)round($available * 1000), $gramsPerUnit);
                $remaining = sprintf('%d %s（%.3f kg）', $whole, $p['source_unit'], $available);
            }
            throw new DomainException(sprintf(
                '庫存不足：%s（%s）需要 %.3f %s，共 %.3f kg。目前現有 %.3f kg，其他訂單已預留 %.3f kg，剩餘可供本單 %s，還缺 %.3f kg。請調整數量或確認補貨後再試。',
                $p['name'], $p['specification'], $quantity, $p['source_unit'], $weight,
                (float)$p['on_hand_kg'], $held, $remaining, $weight - $available
            ));
        }
        $db->prepare("INSERT INTO orders (order_id, source_id, customer_id, channel, received_date, status, delivery_date)
            VALUES (?, ?, ?, ?, ?, 'reserved', ?)
            ON DUPLICATE KEY UPDATE status = 'reserved', delivery_date = VALUES(delivery_date),
                channel = VALUES(channel), customer_id = VALUES(customer_id)")
            ->execute([$orderId, $id, $customer, $channel, $receivedDate, $date]);
        $db->prepare("INSERT INTO order_lines VALUES (?, 1, ?, ?, ?)
            ON DUPLICATE KEY UPDATE sku_id = VALUES(sku_id), quantity = VALUES(quantity), quantity_kg = VALUES(quantity_kg)")
            ->execute([$orderId, $sku, $quantity, $weight]);
    }
    // 這個 LINE 帳號還沒有對應客戶就記住（已有對應不覆蓋，前端會提示是否更新）。
    if ($action === 'reserve' && ($isLine || $isPhone)) lineCustomerRemember($db, $source, $customer);
    $snapshot = state($db);
    $db->commit();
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
