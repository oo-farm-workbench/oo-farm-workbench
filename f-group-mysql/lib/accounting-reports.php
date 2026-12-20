<?php
declare(strict_types=1);

function reportNow(): DateTimeImmutable
{
    return new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei'));
}

function reportPrices(PDO $db,array $input): iterable
{
    $search=mb_strtolower(accountingText($input['search']??null,100,'商品搜尋',false));
    $category=accountingText($input['category']??null,80,'商品類別',false);
    $prices=accountingPrices($db);
    foreach ($db->query('SELECT sku_id,name,category,specification FROM products ORDER BY sku_id') as $product) {
        if (($category!=='' && $product['category']!==$category)
            || !str_contains(mb_strtolower($product['sku_id'].' '.$product['name']),$search)) continue;
        $price=$prices[$product['sku_id']]??null;
        $source=match(true) {
            !$price=>'未定價',
            str_starts_with($price['source_ref']??'','team-demo:')=>'小組統一示範價目',
            $price['operator_label']==='ACC-3 模擬價目'=>'ACC-3 模擬價目',
            default=>'人工設定',
        };
        yield [$product['sku_id'],$product['name'],$product['category'],$product['specification'],
            reportBasis($price['basis']??''),$price['unit_price']??null,$price['revision']??null,
            $price?reportTaipei($price['effective_from']):'',$source,$price['source_ref']??''];
    }
}

function reportTaipei(string $utc): string
{
    return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

function reportBasis(string $basis): string
{
    return ['kg'=>'公斤','box'=>'箱','bag'=>'袋'][$basis]??'';
}

function reportKind(string $kind): string
{
    return $kind==='receivable'?'銷售／應收':'採購／應付';
}

function reportTransactions(PDO $db,string $where,array $params): iterable
{
    $rows=cashQuery($db,"SELECT d.document_id,d.transaction_date,d.kind,COALESCE(d.receipt_id,d.shipment_order_id) source,
        COALESCE(d.customer_id,d.supplier_id) party_id,COALESCE(c.display_name,s.display_name) party_name,
        l.line_no,l.sku_id,p.name,l.specification,l.billed_quantity,l.basis,l.unit_price,l.amount,d.total_amount
        FROM acc_documents d LEFT JOIN acc_document_lines l USING(document_id)
        LEFT JOIN products p USING(sku_id) LEFT JOIN customers c USING(customer_id) LEFT JOIN acc_suppliers s USING(supplier_id)
        WHERE $where ORDER BY d.transaction_date DESC,d.document_id DESC,l.line_no",$params);
    $last=null;
    while ($r=$rows->fetch()) {
        yield [$r['transaction_date'],reportKind($r['kind']),$r['document_id'],$r['source'],$r['party_id'],accountingPartyName($r['party_name']),
            $r['line_no'],$r['sku_id'],$r['name'],$r['specification'],$r['billed_quantity'],
            reportBasis($r['basis']??''),$r['unit_price'],$r['amount'],$last===$r['document_id']?null:$r['total_amount']];
        $last=$r['document_id'];
    }
}

function reportCashRows(iterable $events): iterable
{
    $seen=[];
    foreach ($events as $r) {
        $reverse=$r['event_type']==='reversal';
        $key=$r['event_type'].'-'.$r['payment_id'];
        yield [$reverse?'沖回':'收付款','P-'.$r['payment_id'],reportKind($r['kind']),$r['party_id'],accountingPartyName($r['party_name']),
            $r['effective_date'],reportTaipei($r['recorded_utc']),['cash'=>'現金','transfer'=>'銀行轉帳','other'=>'其他'][$r['method']],
            isset($seen[$key])?null:($reverse?'-'.$r['payment_total']:$r['payment_total']),
            $r['document_id'],$r['shipment_order_id']??$r['receipt_id'],$r['applied'],$r['operator_label'],
            $r['note'],$r['entry_reason'],$reverse?'R-'.$r['reversal_id']:'',
            $reverse?$r['effective_date']:'',$r['reversal_reason'],$reverse?'P-'.$r['payment_id']:''];
        $seen[$key]=true;
    }
}

function reportTransactionHeaders(): array
{
    return ['交易日期','方向','帳務憑證','原始單號','對象編號','對象名稱','明細序號','SKU','品名','規格',
        '實際計價量','計價單位','快照單價','明細金額','憑證總額（首列）'];
}

function reportCashHeaders(): array
{
    return ['異動','付款單號','方向','對象編號','對象名稱','有效日期','登錄時間（台北）','付款方式',
        '付款或沖回全額（首個符合篩選的分配列）','帳務憑證','原始單號','分配金額','操作人（自填）',
        '付款備註','付款補登原因','沖回單號','沖回日期','沖回原因','沖回對應原付款'];
}

function reportStatement(PDO $db,array $input): array
{
    $party=accountingText($input['party']??null,24,'對帳對象');
    $input['action']='statement';
    $data=cashRead($db,$input);
    $parties=array_column($data['parties'],'party_name','party_id');
    if (!array_key_exists($party,$parties)) throw new DomainException('查不到對帳對象。');
    $start=accountingRangeDate($data['month'].'-01');
    $end=$start->modify('last day of this month')->format('Y-m-d');
    $now=reportNow();
    $kind=cashKind($input['kind']??null);
    return [
        'title'=>$kind==='receivable'?'客戶月結對帳單':'供應商月結對帳單',
        'party'=>$party,'name'=>$parties[$party],'month'=>$data['month'],
        'period'=>$start->format('Y-m-d').' ～ '.$end,
        'generated'=>$now->format('Y-m-d H:i:s').'（台北）',
        'provisional'=>$end >= $now->format('Y-m-d'),
        'summary'=>$data['summary'],
        'transactions'=>reportTransactions($db,'d.kind=? AND COALESCE(d.customer_id,d.supplier_id)=? AND d.transaction_date BETWEEN ? AND ?',
            [$kind,$party,$start->format('Y-m-d'),$end]),
        'payments'=>reportCashRows($data['events']),
    ];
}

function reportSummaryLabels(bool $provisional): array
{
    return ['opening'=>'期初未結清','charges'=>'本月新增帳款','payments'=>'本月收付款（正向）',
        'reversals'=>'本月沖回','closing'=>$provisional?'本月暫計餘額':'期末未結清','current_balance'=>'目前未結清'];
}

function reportCsv(PDO $db,array $input,string $type): iterable
{
    if ($type==='prices') {
        yield ['SKU','商品名稱','商品類別','包裝規格','計價單位','有效售價','價格版本','生效時間（台北）','價格來源','來源參照'];
        yield from reportPrices($db,$input);
    } elseif ($type==='transactions') {
        [$where,$params]=accountingTransactionFilter($input,$db);
        yield reportTransactionHeaders();
        yield from reportTransactions($db,$where,$params);
    } elseif ($type==='balances' || $type==='payments') {
        [$where,$params]=cashBalanceFilter($input);
        if ($type==='payments') {
            yield reportCashHeaders();
            yield from reportCashRows(cashEventQuery($db,$where,$params));
        } else {
            yield ['方向','對象編號','對象名稱','交易日期','帳務憑證','原始單號','帳款總額','有效已收付','未結清','付款狀態'];
            $rows=cashQuery($db,"SELECT * FROM acc_balances d WHERE $where ORDER BY d.transaction_date,d.document_id",$params);
            foreach ($rows as $r) {
                yield [reportKind($r['kind']),$r['party_id'],accountingPartyName($r['party_name']),$r['transaction_date'],$r['document_id'],
                    $r['receipt_id']??$r['shipment_order_id'],$r['total_amount'],$r['paid'],$r['outstanding'],
                    ['unpaid'=>'未付款','partial'=>'部分付款','settled'=>'已結清'][$r['status']]];
            }
        }
    } elseif ($type==='statement') {
        $s=reportStatement($db,$input);
        yield [$s['title'],$s['name'],$s['party'],$s['month'],$s['period'],'TWD',$s['generated']];
        yield ['模擬資料・非正式會計憑證',$s['provisional']?'截至查詢時間的暫計結果':'期末餘額以當月底為截點'];
        yield ['補登會按有效日期重算歷史月份。'];
        foreach (reportSummaryLabels($s['provisional']) as $key=>$label) yield [$label,$s['summary'][$key]];
        yield [];
        yield reportTransactionHeaders();
        yield from $s['transactions'];
        yield [];
        yield reportCashHeaders();
        yield from $s['payments'];
    } else {
        throw new DomainException('未知的報表類型。');
    }
}

function reportCsvCell(mixed $value): string
{
    $text=(string)$value;
    // Numeric values come from typed SQL columns. Text is always escaped as text when it can be a formula.
    return preg_match('/^(?:[\t\r\n]|[\s\p{Z}\p{Cf}]*[=+\-@＝＋－＠])/u',$text) ? "'".$text : $text;
}

function reportWriteCsv($stream,iterable $rows): void
{
    fwrite($stream,"\xEF\xBB\xBF");
    foreach ($rows as $row) {
        // Only explicit decimal fields may preserve a leading minus. The signed decimal
        // cannot introduce a spreadsheet formula because it contains no other syntax.
        $safe=array_map(static function($value) {
            return is_string($value) && preg_match('/^-[0-9]+\.[0-9]{2}$/D',$value) ? $value : reportCsvCell($value);
        },$row);
        fputcsv($stream,$safe,',','"','',"\r\n");
    }
}
