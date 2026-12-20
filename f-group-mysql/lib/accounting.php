<?php
declare(strict_types=1);
require_once __DIR__ . '/order-numbers.php';

function accountingEnabled(PDO $db): bool
{
    $enabled = (string)getenv('OO_FARM_ACCOUNTING_ENABLED');
    if ($enabled === '' || $enabled === '0') return false;
    if ($enabled !== '1') throw new RuntimeException('Invalid accounting configuration.');

    static $verified = null;
    $verified ??= new WeakMap();
    if (isset($verified[$db])) return true;

    $schema = $db->query('SELECT DATABASE()')->fetchColumn();
    $configured = (string)getenv('OO_FARM_ACCOUNTING_SCHEMA');
    if ($configured !== '') {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $configured) || $schema !== $configured
            || getenv('OO_FARM_DEMO_MODE') !== '1') {
            throw new RuntimeException('Accounting requires the configured classroom demonstration schema.');
        }
        if (PHP_SAPI !== 'cli' && !isDemoWorkbenchRequest()) {
            throw new RuntimeException('Accounting requires the restricted classroom demonstration workbench.');
        }
    } elseif (!in_array($schema, [
        'oo_farm_accounting_integration', 'oo_farm_accounting_integration_fresh',
        'oo_farm_accounting_integration_test', 'oo_farm_accounting_integration_acc6c_posting',
        'oo_farm_accounting_integration_acc6c_payments', 'oo_farm_accounting_integration_acc6c_reports',
        'oo_farm_accounting_integration_acc6c_multi',
    ], true)) {
        throw new RuntimeException('Configure the accounting deployment schema.');
    } elseif (PHP_SAPI !== 'cli' && !isLoopbackWorkbench()) {
        throw new RuntimeException('The local accounting schema is limited to loopback.');
    }

    accountingCheckSchema($db);
    $verified[$db] = true;
    return true;
}

/** Structural signature of core 010–011 and accounting 001–003. Read-only. */
function accountingCheckSchema(PDO $db): void
{
    $count = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND (
        (engine='InnoDB' AND table_name IN (
            'acc_suppliers','acc_product_prices','acc_order_price_sets','acc_order_price_lines','acc_documents',
            'acc_document_lines','acc_payments','acc_payment_allocations','acc_payment_reversals',
            'shipment_lines','products','orders','order_lines','shipments','receipts'
        )) OR (table_type='VIEW' AND table_name IN ('acc_balances','acc_cash_events','inventory_availability')))")->fetchColumn();
    $columns = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND
        (table_name,column_name) IN (
            ('acc_product_prices','source_ref'),('products','unit_price'),('shipment_lines','line_no'),
            ('acc_order_price_sets','price_signature'),('acc_documents','shipment_order_id'),
            ('acc_payment_allocations','document_id'),('acc_payments','request_key'),
            ('acc_payment_reversals','payment_id'),('acc_cash_events','effective_date'),('acc_balances','outstanding')
        )")->fetchColumn();
    $keys = $db->query("SELECT COUNT(DISTINCT CONCAT(table_name, '.', only_column)) FROM (
        SELECT table_name, MIN(column_name) AS only_column FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND non_unique=0
            AND table_name IN ('acc_documents','acc_payments','acc_payment_reversals')
        GROUP BY table_name,index_name HAVING COUNT(*)=1
    ) keys_found WHERE (table_name, only_column) IN (
        ('acc_documents','shipment_order_id'),('acc_documents','receipt_id'),('acc_payments','request_key'),
        ('acc_payment_reversals','payment_id')
    )")->fetchColumn();
    if ((int)$count !== 18 || (int)$columns !== 10 || (int)$keys !== 4) {
        throw new RuntimeException('Accounting migrations are incomplete.');
    }
}

function accountingPartyName(?string $name): ?string
{
    return $name === null ? null : preg_replace('/(?:\s*[（(]虛構[）)])+$/u', '', trim($name));
}

function accountingPartyRows(array $rows, string $field = 'party_name'): array
{
    foreach ($rows as &$row) {
        $row[$field] = accountingPartyName($row[$field]);
    }
    return $rows;
}

function accountingTransaction(PDO $db): void
{
    if (!$db->inTransaction()) {
        throw new LogicException('Accounting writes require the existing workbench transaction.');
    }
}

function accountingText(mixed $value, int $limit, string $label, bool $required = true): string
{
    $text = is_string($value) ? trim($value) : '';
    if (($required && $text === '') || mb_strlen($text) > $limit) {
        throw new DomainException('請填寫有效的' . $label . '。');
    }
    return $text;
}

function accountingPrice(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D', $value) || trim($value, '0.') === '') {
        throw new DomainException('單價必須大於零，最多十位整數及四位小數。');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    return (ltrim($whole, '0') ?: '0') . '.' . str_pad($fraction, 4, '0');
}

function accountingBases(array $product): array
{
    return match ([$product['conversion_mode'], $product['source_unit']]) {
        ['fixed', '箱'] => ['box'],
        ['fixed', '袋'] => ['bag'],
        default => ['kg']
    };
}

function accountingLine(PDO $db, array $line, mixed $basis, mixed $price): array
{
    if (!in_array($basis, accountingBases($line), true)) {
        throw new DomainException('計價單位與商品包裝不相容。變動重量品只能按公斤計價。');
    }
    $unitPrice = accountingPrice($price);
    $quantity = (string)($basis === 'kg' ? $line['quantity_kg'] : $line['quantity']);
    if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $quantity) || trim($quantity, '0.') === '') {
        throw new DomainException('實際計價數量超出範圍或尚未確認。');
    }
    $calculate = $db->prepare('SELECT CAST(ROUND(CAST(? AS DECIMAL(14,4)) * CAST(? AS DECIMAL(12,3)), 2) AS DECIMAL(24,2))');
    $calculate->execute([$unitPrice, $quantity]);
    $amount=$calculate->fetchColumn();
    if ($amount==='0.00') throw new DomainException('交易明細金額須大於 0 元。');
    return ['line_no' => (int)$line['line_no'], 'sku_id' => $line['sku_id'],
        'specification' => $line['specification'], 'basis' => $basis, 'unit_price' => $unitPrice,
        'billed_quantity' => $quantity, 'amount' => $amount];
}

function accountingTotal(PDO $db, array $lines): string
{
    $parts = implode(' + ', array_fill(0, count($lines), 'CAST(? AS DECIMAL(24,2))'));
    $sum = $db->prepare("SELECT CAST($parts AS DECIMAL(24,2))");
    $sum->execute(array_column($lines, 'amount'));
    return $sum->fetchColumn();
}

function accountingPrices(PDO $db): array
{
    return array_column($db->query("SELECT p.sku_id,p.price_id,p.basis,p.unit_price,p.effective_from,p.source_ref,p.operator_label,
        (SELECT COUNT(*) FROM acc_product_prices versions WHERE versions.sku_id=p.sku_id AND versions.effective_from<=p.effective_from) AS revision
        FROM acc_product_prices p JOIN (
            SELECT sku_id,MAX(effective_from) AS effective_from FROM acc_product_prices
            WHERE effective_from <= UTC_TIMESTAMP(6) GROUP BY sku_id
        ) active USING (sku_id,effective_from)")->fetchAll(), null, 'sku_id');
}

function accountingSaveDefault(PDO $db, array $input): void
{
    accountingTransaction($db);
    $sku = accountingText($input['sku'] ?? null, 24, '商品');
    $stmt = $db->prepare('SELECT source_unit,conversion_mode FROM products WHERE sku_id=? FOR UPDATE');
    $stmt->execute([$sku]);
    $product = $stmt->fetch();
    $basis = $input['basis'] ?? null;
    if (!$product || !in_array($basis, accountingBases($product), true)) {
        throw new DomainException('找不到商品，或計價單位與包裝不相容。');
    }
    $price = accountingPrice($input['unit_price'] ?? null);
    $operator = accountingText($input['operator'] ?? null, 80, '價格設定人');
    $current = accountingPrices($db)[$sku] ?? null;
    if ((string)($current['price_id'] ?? '0') !== (string)($input['expected_price_id'] ?? '')) {
        throw new DomainException('預設售價已有新版本，請重新讀取。');
    }
    if (!$current || $current['basis'] !== $basis || $current['unit_price'] !== $price) {
        $db->prepare('INSERT INTO acc_product_prices (sku_id,basis,unit_price,effective_from,operator_label,is_simulated)
            VALUES (?,?,?,UTC_TIMESTAMP(6),?,TRUE)')->execute([$sku,$basis,$price,$operator]);
        $db->prepare("UPDATE products SET unit_price=CASE WHEN CAST(? AS DECIMAL(14,4)) < 9999999999.9950
            THEN ROUND(CAST(? AS DECIMAL(14,4)),2) ELSE NULL END WHERE sku_id=?")->execute([$price,$price,$sku]);
    }
}

function accountingOrder(PDO $db, string $orderId): array
{
    $header = $db->prepare("SELECT customer_id,delivery_date,status FROM orders WHERE order_id=?");
    $header->execute([$orderId]);
    $order = $header->fetch();
    $query = $db->prepare('SELECT l.line_no,l.sku_id,l.quantity,l.quantity_kg,p.specification,p.source_unit,p.conversion_mode
        FROM order_lines l JOIN products p USING(sku_id) WHERE l.order_id=? ORDER BY l.line_no');
    $query->execute([$orderId]);
    $lines = $query->fetchAll();
    if (!$order || !$lines) {
        throw new DomainException('找不到可核對價格的訂單明細。');
    }
    $order['lines'] = $lines;
    $order['signature'] = accountingDigest([$order['customer_id'],$order['delivery_date'],$lines]);
    return $order;
}

function accountingDigest(array $value): string
{
    ksort($value);
    return hash('sha256',json_encode($value, JSON_THROW_ON_ERROR));
}

function accountingLatest(PDO $db, string $orderId): array|false
{
    $q = $db->prepare('SELECT * FROM acc_order_price_sets WHERE order_id=? ORDER BY revision_no DESC LIMIT 1');
    $q->execute([$orderId]);
    return $q->fetch();
}

/** 價格確認人沒填時記這個（2026-12-20 yy：售價一律先用價目表，不用每張單手動確認）。 */
const ACCOUNTING_DEFAULT_OPERATOR = '價目表預設';

/**
 * 交易售價：預設全部用價目表（acc_product_prices 生效價），確認人／原因都可以不填。
 * - $input 為 null（或沒有 lines）時整單直接套價目表價。
 * - 某行沒帶單價、或前端行數對不上時，該行用價目表價（先依位置、再依 SKU 對應）。
 * - 只有「改價」（和價目表、也和前一版已確認價不同）才要求填原因；其餘補確認／重新確認自動記原因。
 * - 確認人沒填記「價目表預設」。
 */
function accountingLockPrices(PDO $db, string $orderId, mixed $input, bool $newReservation = false, bool $legacy = false): void
{
    accountingTransaction($db);
    if ($input === null || (is_array($input) && !isset($input['lines']))) {
        $input = ['lines' => []] + (is_array($input) ? $input : []);
    }
    if (!is_array($input) || !is_array($input['lines']) || !array_is_list($input['lines'])
        || (isset($input['expected_revision']) && (!is_int($input['expected_revision']) || $input['expected_revision'] < 0))) {
        throw new DomainException('交易售價資料格式錯誤，請重新讀取後再試。');
    }
    $order = accountingOrder($db,$orderId);
    if ($order['status'] !== 'reserved') {
        throw new DomainException('訂單狀態已變更，請重新核對價格。');
    }
    $prior = accountingLatest($db,$orderId);
    $priorLines = [];
    if ($prior) {
        $q = $db->prepare('SELECT sku_id,basis,unit_price FROM acc_order_price_lines WHERE price_set_id=?');
        $q->execute([$prior['price_set_id']]);
        foreach ($q->fetchAll() as $old) $priorLines[$old['sku_id']] ??= $old;
    }
    $operator = accountingText($input['operator'] ?? null,80,'價格確認人',false);
    if ($operator === '') $operator = ACCOUNTING_DEFAULT_OPERATOR;
    $reason = accountingText($input['reason'] ?? null,500,'價格變更原因',false);
    $defaults = accountingPrices($db);
    $given = $input['lines'];
    $used = [];
    $rows = [];
    $edited = false;
    $stale = false;
    $changedFromPrior = false;
    foreach ($order['lines'] as $i => $line) {
        $default = $defaults[$line['sku_id']] ?? null;
        if (!$default) throw new DomainException('商品缺少有效預設售價，請先到「商品價目」補上價目表價格。');
        $candidate = null;
        if (is_array($given[$i] ?? null) && ($given[$i]['sku_id'] ?? null) === $line['sku_id'] && !isset($used[$i])) {
            $candidate = $given[$i];
            $used[$i] = true;
        } else {
            foreach ($given as $j => $other) {
                if (!isset($used[$j]) && is_array($other) && ($other['sku_id'] ?? null) === $line['sku_id']) {
                    $candidate = $other;
                    $used[$j] = true;
                    break;
                }
            }
        }
        $price = is_array($candidate) && is_string($candidate['unit_price'] ?? null) && trim($candidate['unit_price']) !== ''
            ? trim($candidate['unit_price']) : $default['unit_price'];
        $basis = is_array($candidate) && in_array($candidate['basis'] ?? null, accountingBases($line), true)
            ? $candidate['basis'] : $default['basis'];
        $row = accountingLine($db,$line,$basis,$price);
        $old = $priorLines[$line['sku_id']] ?? null;
        $isDefault = $row['basis'] === $default['basis'] && $row['unit_price'] === $default['unit_price'];
        $isPrior = $old && $row['basis'] === $old['basis'] && $row['unit_price'] === $old['unit_price'];
        $edited = $edited || (!$isDefault && !$isPrior);
        $changedFromPrior = $changedFromPrior || ($prior && !$isPrior);
        // 前端拿的是舊版價目、又改了價：請重新讀取（照新價目表就不擋）。
        if (is_array($candidate) && isset($candidate['default_price_id'])
            && (string)$candidate['default_price_id'] !== (string)$default['price_id'] && !$isDefault && !$isPrior) {
            $stale = true;
        }
        $rows[] = $row + ['default_price_id' => $default['price_id']];
    }
    $signature = accountingDigest(array_map(static fn(array $row): array => [$row['sku_id'],$row['basis'],$row['unit_price']],$rows));
    if ($prior && !$newReservation && hash_equals($prior['order_signature'],$order['signature'])
        && hash_equals($prior['price_signature'],$signature)) {
        return;
    }
    $revision = (int)($prior['revision_no'] ?? 0);
    if (isset($input['expected_revision']) && $input['expected_revision'] !== $revision && ($edited || $changedFromPrior)) {
        throw new DomainException('交易價格已有新版本，請先重新讀取。');
    }
    if ($stale) {
        throw new DomainException('價目表售價已更新，請重新讀取後確認。');
    }
    if ($edited && $reason === '') {
        throw new DomainException('單價和價目表不同：請填寫調價原因（照價目表就不用填）。');
    }
    if ($reason === '' && ($prior || $legacy)) {
        $reason = $prior && !$legacy ? '依價目表／前次確認價格重新確認（未改價）' : '依價目表預設價格補確認（未改價）';
    }
    $db->prepare('INSERT INTO acc_order_price_sets
        (order_id,revision_no,customer_id,order_signature,price_signature,operator_label,change_reason,is_simulated)
        VALUES (?,?,?,?,?,?,?,TRUE)')->execute([$orderId,$revision+1,$order['customer_id'],$order['signature'],
            $signature,$operator,$reason !== '' ? $reason : null]);
    $id = $db->lastInsertId();
    $insert = $db->prepare('INSERT INTO acc_order_price_lines
        (price_set_id,line_no,sku_id,specification,default_price_id,basis,unit_price,billed_quantity,estimated_amount)
        VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($rows as $row) {
        $insert->execute([$id,$row['line_no'],$row['sku_id'],$row['specification'],$row['default_price_id'],
            $row['basis'],$row['unit_price'],$row['billed_quantity'],$row['amount']]);
    }
}

/** 沒有價格快照的已預留訂單：依價目表鎖定（確認人 $operator）。已有快照不動。回傳是否新鎖。 */
function accountingEnsureDefaultPrices(PDO $db, string $orderId, string $operator, string $reason): bool
{
    if (accountingLatest($db,$orderId)) return false;
    accountingLockPrices($db,$orderId,['operator'=>$operator,'reason'=>$reason,'lines'=>[]],false,true);
    return true;
}

/**
 * 批次補鎖：所有已預留、還沒有價格快照的訂單依價目表鎖價（cli/backfill-default-prices.php）。
 * 已出貨的舊單不補（組員 05bf510 設計：歷史舊單只在帳務總覽「歷史展示交易」試算，不計入應收）。
 */
function accountingBackfillDefaultPrices(PDO $db, bool $apply): array
{
    accountingTransaction($db);
    $orders = $db->query("SELECT o.order_id,o.order_no,o.customer_id,c.display_name AS customer_name,o.delivery_date
        FROM orders o LEFT JOIN customers c USING(customer_id)
        WHERE o.status='reserved' AND NOT EXISTS (SELECT 1 FROM acc_order_price_sets s WHERE s.order_id=o.order_id)
        ORDER BY o.delivery_date,o.order_id" . ($apply ? ' FOR UPDATE' : ''))->fetchAll();
    $defaults = accountingPrices($db);
    $result = ['mode'=>$apply ? 'apply' : 'dry-run','orders'=>[],'total'=>'0.00','skipped'=>[]];
    $cents = 0;
    foreach ($orders as $order) {
        try {
            $detail = accountingOrder($db,$order['order_id']);
            $lines = [];
            $sum = 0;
            foreach ($detail['lines'] as $line) {
                $default = $defaults[$line['sku_id']] ?? null;
                if (!$default) throw new DomainException('商品 '.$line['sku_id'].' 沒有價目表價格');
                $row = accountingLine($db,$line,$default['basis'],$default['unit_price']);
                $lines[] = ['sku_id'=>$row['sku_id'],'basis'=>$row['basis'],'unit_price'=>$row['unit_price'],
                    'billed_quantity'=>$row['billed_quantity'],'amount'=>$row['amount']];
                $sum += (int)round((float)$row['amount'] * 100);
            }
            if ($apply) {
                accountingEnsureDefaultPrices($db,$order['order_id'],ACCOUNTING_DEFAULT_OPERATOR.'（批次補登）',
                    '依價目表預設價格批次補登（未改價）');
            }
            $cents += $sum;
            $result['orders'][] = ['order_id'=>$order['order_id'],'order_no'=>$order['order_no'] ?? null,
                'customer'=>accountingPartyName($order['customer_name']),'delivery_date'=>$order['delivery_date'],
                'amount'=>number_format($sum / 100,2,'.',''),'lines'=>$lines];
        } catch (DomainException $e) {
            $result['skipped'][] = ['order_id'=>$order['order_id'],'reason'=>$e->getMessage()];
        }
    }
    $result['total'] = number_format($cents / 100,2,'.','');
    $result['shipped_without_snapshot'] = (int)$db->query("SELECT COUNT(*) FROM orders o WHERE o.status='shipped'
        AND NOT EXISTS (SELECT 1 FROM acc_order_price_sets s WHERE s.order_id=o.order_id)")->fetchColumn();
    $result['shipped_with_shipment_unposted'] = (int)$db->query("SELECT COUNT(*) FROM shipments sh
        WHERE NOT EXISTS (SELECT 1 FROM acc_documents d WHERE d.shipment_order_id=sh.order_id)")->fetchColumn();
    return $result;
}

/** 模擬進價（migrations/019 product_purchase_prices）；表不存在回空陣列。 */
function accountingPurchasePrices(PDO $db): array
{
    $exists = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name='product_purchase_prices'")->fetchColumn();
    if (!(int)$exists) return [];
    return array_column($db->query('SELECT sku_id,basis,unit_price,source_note FROM product_purchase_prices')->fetchAll(),
        null,'sku_id');
}

function accountingTaipeiDate(string|int $epoch): string
{
    return (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d');
}

function accountingPostDocument(PDO $db, array $header, array $lines): void
{
    accountingTransaction($db);
    $db->prepare('INSERT INTO acc_documents
        (kind,receipt_id,shipment_order_id,customer_id,supplier_id,price_set_id,
         request_digest,transaction_date,operator_label,total_amount,is_simulated)
        VALUES (?,?,?,?,?,?,?,?,?,?,TRUE)')->execute([...$header,accountingTotal($db,$lines)]);
    $id = $db->lastInsertId();
    $stmt = $db->prepare('INSERT INTO acc_document_lines
        (document_id,line_no,sku_id,specification,basis,unit_price,billed_quantity,amount) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($lines as $line) {
        $stmt->execute([$id,...array_values($line)]);
    }
}

function accountingPostReceipt(PDO $db, string $receiptId, array $input, string $digest): void
{
    if (!(int)$db->query('SELECT COUNT(*) FROM acc_suppliers WHERE active=TRUE')->fetchColumn()) {
        throw new DomainException('帳務模組已開啟但尚未建立供應商，入庫必須選供應商才能產生應付帳款；請先建立供應商（migrations/018-demo-suppliers.sql）再入庫。');
    }
    $supplier = accountingText($input['supplier_id'] ?? null,24,'供應商');
    $match = $db->prepare('SELECT 1 FROM acc_suppliers WHERE supplier_id=? AND active=TRUE');
    $match->execute([$supplier]);
    if (!$match->fetchColumn()) throw new DomainException('請選擇啟用中的模擬供應商。');
    $query = $db->prepare('SELECT r.sku_id,r.quantity,r.quantity_kg,r.operator_name,
        UNIX_TIMESTAMP(r.received_at) AS epoch,p.source_unit,p.conversion_mode,p.specification
        FROM receipts r JOIN products p USING(sku_id) WHERE r.receipt_id=?');
    $query->execute([$receiptId]);
    $receipt = $query->fetch();
    $line = accountingLine($db,$receipt + ['line_no'=>1],$input['purchase_basis'] ?? null,$input['purchase_price'] ?? null);
    accountingPostDocument($db,['payable',$receiptId,null,null,$supplier,null,$digest,
        accountingTaipeiDate($receipt['epoch']),$receipt['operator_name']],[$line]);
}

function accountingShipmentReplay(PDO $db, string $orderId, array $input): bool
{
    $q = $db->prepare('SELECT request_digest FROM acc_documents WHERE shipment_order_id=?');
    $q->execute([$orderId]);
    $digest = $q->fetchColumn();
    if ($digest === false) return false;
    if (!hash_equals($digest,accountingDigest($input))) {
        throw new DomainException('這張出貨單已入帳，重送內容與原交易不同。');
    }
    return true;
}

function accountingPostShipment(PDO $db, string $orderId, array $input): void
{
    $order = accountingOrder($db,$orderId);
    $snapshot = accountingLatest($db,$orderId);
    if (!$snapshot || !hash_equals($snapshot['order_signature'],$order['signature'])) {
        // 出貨前沒有價格快照（舊預留單）：api.php postShipment 已先依價目表自動鎖定；走到這裡代表訂單在鎖價後被改過。
        throw new DomainException('出貨前請回訂單覆核補確認並鎖定售價。');
    }
    $query=$db->prepare('SELECT sl.line_no,sl.sku_id,sl.quantity,sl.quantity_kg,
        price.sku_id AS price_sku,price.specification AS price_spec,price.basis,price.unit_price,
        s.operator_name,UNIX_TIMESTAMP(s.shipped_at) AS epoch
        FROM shipment_lines sl JOIN shipments s USING(order_id)
        LEFT JOIN acc_order_price_lines price ON price.price_set_id=? AND price.line_no=sl.line_no
        WHERE sl.order_id=? ORDER BY sl.line_no');
    $query->execute([$snapshot['price_set_id'],$orderId]);
    $ships=$query->fetchAll();
    if (count($ships)!==count($order['lines'])) throw new DomainException('整單出貨明細不完整。');
    $lines=[];
    foreach ($ships as $i=>$ship) {
        $line=$order['lines'][$i];
        if ((int)$ship['line_no']!==(int)$line['line_no'] || $ship['sku_id']!==$line['sku_id']
            || $ship['sku_id']!==$ship['price_sku'] || $line['specification']!==$ship['price_spec']
            || $ship['quantity']!==$line['quantity'] || $ship['quantity_kg']!==$line['quantity_kg']) {
            throw new DomainException('出貨品項、規格或數量與交易價格快照不符。');
        }
        $lines[]=accountingLine($db,$ship+$line,$ship['basis'],$ship['unit_price']);
    }
    accountingPostDocument($db,['receivable',null,$orderId,$order['customer_id'],null,$snapshot['price_set_id'],
        accountingDigest($input),accountingTaipeiDate($ships[0]['epoch']),$ships[0]['operator_name']],$lines);
}

function accountingState(PDO $db): array
{
    $locked = [];
    $snapshots = $db->query("SELECT s.order_id,s.revision_no,s.locked_at,l.line_no,l.sku_id,l.basis,l.unit_price,
        l.billed_quantity,l.estimated_amount FROM acc_order_price_sets s
        JOIN orders o ON o.order_id=s.order_id AND o.status IN ('reserved','pending')
        JOIN acc_order_price_lines l USING(price_set_id)
        WHERE s.revision_no=(SELECT MAX(other.revision_no) FROM acc_order_price_sets other WHERE other.order_id=s.order_id)
        ORDER BY l.line_no")->fetchAll();
    foreach ($snapshots as $row) {
        $locked[$row['order_id']]['revision'] = (int)$row['revision_no'];
        $locked[$row['order_id']]['lines'][] = $row;
    }
    return [
        'prices' => accountingPrices($db), 'locked' => $locked, 'purchase_prices' => accountingPurchasePrices($db),
        'default_operator' => ACCOUNTING_DEFAULT_OPERATOR,
        'suppliers' => accountingPartyRows($db->query('SELECT supplier_id,display_name FROM acc_suppliers WHERE active=TRUE ORDER BY supplier_id')->fetchAll(), 'display_name'),
    ];
}

function accountingRangeDate(mixed $value): DateTimeImmutable
{
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Asia/Taipei')) : false;
    if (!$date || $date->format('Y-m-d') !== $value) throw new DomainException('請輸入有效日期。');
    return $date;
}

function accountingTransactionFilter(array $input, ?PDO $db = null): array
{
    $now = new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei'));
    $monthStart = $now->modify('first day of this month')->format('Y-m-d');
    $monthEnd = $now->modify('last day of this month')->format('Y-m-d');
    $from = accountingRangeDate($input['from'] ?? $monthStart);
    $to = accountingRangeDate($input['to'] ?? $monthEnd);
    if ($from > $to) throw new DomainException('起始日不得晚於結束日。');
    $source = accountingText($input['source'] ?? null,80,'原始單號',false);
    $kind = $input['kind'] ?? '';
    if (!in_array($kind,['','receivable','payable'],true)) throw new DomainException('帳務類型無效。');
    $where = 'd.transaction_date BETWEEN ? AND ?';
    $params = [$from->format('Y-m-d'),$to->format('Y-m-d')];
    if ($kind !== '') {
        $where .= ' AND d.kind=?';
        $params[] = $kind;
    }
    if ($source !== '') {
        // 也可以用訂單編號（新號或舊號）搜尋：lib/order-numbers.php 對應回內部單號。
        $ids = $db && function_exists('orderNumberSearchIds') ? orderNumberSearchIds($db,$source) : [];
        $where .= ' AND (LOCATE(?,COALESCE(d.shipment_order_id,d.receipt_id)) > 0'
            . ($ids ? ' OR d.shipment_order_id IN (' . implode(',',array_fill(0,count($ids),'?')) . ')' : '') . ')';
        $params[] = $source;
        array_push($params,...$ids);
    }
    return [$where,$params];
}

function accountingDemoSales(PDO $db, string $from, string $to, string $source): array
{
    require_once __DIR__.'/customer-master.php';

    $zone = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
    $db->exec("SET time_zone = '+08:00'");
    try {
        $rows = salesReportRows($db, false, true);
    } finally {
        $db->prepare('SET time_zone = ?')->execute([$zone]);
    }

    $numbers = $source !== '' ? orderNumberSearchIds($db, $source) : [];
    $result = [];
    foreach ($rows as $row) {
        if ($row['sale_date'] === null || $row['sale_date'] < $from || $row['sale_date'] > $to ||
            ($source !== '' && stripos($row['order_id'], $source) === false && !in_array($row['order_id'], $numbers, true))) continue;
        [$amount] = salesReportLineValue($row);
        $id = $row['order_id'];
        $result[$id] ??= [
            'date'=>$row['sale_date'], 'order_id'=>$id,
            'party_name'=>accountingPartyName($row['customer_name']), 'items'=>[], 'amount_cents'=>0, 'unpriced'=>0,
        ];
        $result[$id]['items'][] = $row['product_name'].' '.$row['specification'];
        if ($amount === null) {
            $result[$id]['unpriced']++;
        } else {
            $result[$id]['amount_cents'] += (int)round($amount * 100);
        }
    }
    $result = array_values($result);
    usort($result, static fn(array $a, array $b): int => [$b['date'],$b['order_id']] <=> [$a['date'],$a['order_id']]);
    return $result;
}

function accountingOverview(PDO $db,array $input): array
{
    [$where,$params]=accountingTransactionFilter($input,$db);
    $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei'));
    $monthStart=$now->modify('first day of this month')->format('Y-m-d');
    $monthEnd=$now->modify('last day of this month')->format('Y-m-d');
    $page = filter_var($input['page'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
    if ($page === false) throw new DomainException('查詢頁碼無效。');
    $count = $db->prepare("SELECT COUNT(*) FROM acc_documents d WHERE $where");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $size = 20;
    $page = min($page,max(1,(int)ceil($total/$size)));
    $offset = ($page-1)*$size;
    $list = $db->prepare("SELECT d.document_id,d.kind,d.receipt_id,d.shipment_order_id,d.transaction_date,
        d.total_amount,d.currency,d.is_simulated,COALESCE(c.display_name,s.display_name) AS party_name
        FROM acc_documents d LEFT JOIN customers c USING(customer_id) LEFT JOIN acc_suppliers s USING(supplier_id)
        WHERE $where ORDER BY d.transaction_date DESC,d.document_id DESC LIMIT $size OFFSET $offset");
    $list->execute($params);
    $totals=accountingPeriodTotals($db,$monthStart,$monthEnd);
    $chartMonth=$input['chart_month']??substr($monthStart,0,7);
    if (!is_string($chartMonth) || !preg_match('/^\d{4}-\d{2}$/D',$chartMonth) || str_starts_with($chartMonth,'0000-'))
        throw new DomainException('圖表月份無效。');
    $chartStart=accountingRangeDate($chartMonth.'-01');
    $chartEnd=$chartStart->modify('last day of this month')->format('Y-m-d');
    $days=accountingPeriodDays($db,$chartStart,$chartEnd);
    $demoSales = [];
    if (($input['demo_sales'] ?? '') === '1' && ($input['kind'] ?? '') !== 'payable') {
        $demoSales = accountingDemoSales($db, $params[0], $params[1], trim((string)($input['source'] ?? '')));
    }
    return ['month'=>substr($monthStart,0,7),'chart_month'=>$chartMonth,'from'=>$params[0],'to'=>$params[1],
        'demo_sales'=>$demoSales,'totals'=>array_intersect_key($totals,['sales'=>true,'purchases'=>true]),'days'=>$days,'documents'=>accountingPartyRows($list->fetchAll()),'page'=>$page,'per_page'=>$size,'total'=>$total];
}

function accountingDocumentDetail(PDO $db, mixed $id): array
{
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D',$id)) throw new DomainException('交易編號無效。');
    $query = $db->prepare("SELECT d.document_id,d.kind,d.receipt_id,d.shipment_order_id,d.transaction_date,d.recorded_at,
        d.operator_label,d.total_amount,d.is_simulated,d.currency,COALESCE(c.display_name,s.display_name) AS party_name,
        f.fax_id,COALESCE(r.lot_reference,sh.lot_reference) AS lot_reference
        FROM acc_documents d LEFT JOIN customers c USING(customer_id)
        LEFT JOIN acc_suppliers s USING(supplier_id) LEFT JOIN fax_order_links f ON f.order_id=d.shipment_order_id
        LEFT JOIN receipts r ON r.receipt_id=d.receipt_id LEFT JOIN shipments sh ON sh.order_id=d.shipment_order_id
        WHERE d.document_id=?");
    $query->execute([$id]);
    $row = $query->fetch();
    if (!$row) throw new DomainException('查不到該筆帳務交易。');
    $lines = $db->prepare('SELECT line_no,l.sku_id,p.name,l.specification,l.basis,l.unit_price,l.billed_quantity,l.amount
        FROM acc_document_lines l LEFT JOIN products p USING(sku_id) WHERE l.document_id=? ORDER BY line_no');
    $lines->execute([$id]);
    $row['party_name'] = accountingPartyName($row['party_name']);
    return $row + ['lines'=>$lines->fetchAll()];
}

function accountingPeriodTotals(PDO $db,string $from,string $to): array
{
    $statement=$db->prepare("SELECT
        COALESCE(SUM(IF(kind='receivable',total_amount,0)),0.00) sales,
        COALESCE(SUM(IF(kind='payable',total_amount,0)),0.00) purchases,
        COUNT(IF(kind='receivable',1,NULL)) sales_count,COUNT(IF(kind='payable',1,NULL)) purchases_count
        FROM acc_documents WHERE transaction_date BETWEEN ? AND ?");
    $statement->execute([$from,$to]);
    return $statement->fetch();
}

function accountingPeriodDays(PDO $db,DateTimeImmutable $start,string $end): array
{
    $daily=$db->prepare("SELECT transaction_date AS day,SUM(IF(kind='receivable',total_amount,0)) sales,
        SUM(IF(kind='payable',total_amount,0)) purchases FROM acc_documents
        WHERE transaction_date BETWEEN ? AND ? GROUP BY transaction_date ORDER BY transaction_date");
    $daily->execute([$start->format('Y-m-d'),$end]);
    $values=array_column($daily->fetchAll(),null,'day');
    $days=[];
    for ($d=$start;$d->format('Y-m-d')<=$end;$d=$d->modify('+1 day')) {
        $key=$d->format('Y-m-d');
        $days[]=$values[$key]??['day'=>$key,'sales'=>'0.00','purchases'=>'0.00'];
    }
    return $days;
}
