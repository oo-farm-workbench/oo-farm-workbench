<?php
declare(strict_types=1);

function cashQuery(PDO $db, string $sql, array $params=[]): PDOStatement
{
    $q=$db->prepare($sql);
    $q->execute($params);
    return $q;
}

function cashToday(): string
{
    return (new DateTimeImmutable('today',new DateTimeZone('Asia/Taipei')))->format('Y-m-d');
}

function cashKind(mixed $kind): string
{
    if (!in_array($kind,['receivable','payable'],true)) throw new DomainException('帳款類型無效。');
    return $kind;
}

function cashAmount(mixed $value): int
{
    if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D',$value,$m))
        throw new DomainException('金額最多十二位整數、兩位小數。');
    $cents=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    if ($cents===0) throw new DomainException('金額須大於零。');
    return $cents;
}

function cashDecimal(int $cents): string
{
    return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
}

function cashId(mixed $value): int
{
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id===false) throw new DomainException('單號無效。');
    return $id;
}

function cashSave(PDO $db,array $input): array
{
    $kind=cashKind($input['kind']??null);
    $party=accountingText($input['party']??null,24,'帳款對象');
    $operator=accountingText($input['operator']??null,80,'登錄人');
    $method=$input['method']??null;
    if (!in_array($method,['cash','transfer','other'],true)) throw new DomainException('收付款方式無效。');
    $date=accountingRangeDate($input['date']??null)->format('Y-m-d');
    $today=cashToday();
    if ($date>$today) throw new DomainException('收付款日期不得晚於今日。');
    $note=accountingText($input['note']??null,500,'備註',false);
    $reason=accountingText($input['reason']??null,500,'補登原因',$date<$today);
    $key=$input['key']??'';
    if (!is_string($key)||!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$key)) throw new DomainException('請求識別無效。');
    $amount=cashAmount($input['amount']??null);
    $rows=$input['allocations']??null;
    if (!is_array($rows)||count($rows)<1||count($rows)>100) throw new DomainException('請選擇 1 至 100 筆帳款。');
    $parts=[];
    foreach ($rows as $row) {
        $id=cashId($row['document_id']??null);
        if (isset($parts[$id])) throw new DomainException('帳款重複。');
        $parts[$id]=cashAmount($row['amount']??null);
    }
    if (array_sum($parts)!==$amount) throw new DomainException('各筆分配合計必須等於本次收付款。');
    ksort($parts,SORT_NUMERIC);
    $digest=accountingDigest([$kind,$party,$operator,$method,$date,$note,$reason,$amount,$parts]);
    // Insert the request key first. InnoDB waits for an overlapping request to commit or roll back.
    try {
        cashQuery($db,'INSERT INTO acc_payments(request_key,digest,kind,party_id,payment_date,amount,method,operator_label,note,entry_reason)
            VALUES(?,?,?,?,?,?,?,?,?,?)',[$key,$digest,$kind,$party,$date,cashDecimal($amount),$method,$operator,$note,$reason]);
    } catch (PDOException $error) {
        if (($error->errorInfo[1]??0)!==1062) throw $error;
        $prior=cashQuery($db,'SELECT payment_id,digest FROM acc_payments WHERE request_key=?',[$key])->fetch();
        if (!$prior || $prior['digest']!==$digest) throw new DomainException('此請求識別已用於不同內容。');
        return ['payment_id'=>$prior['payment_id'],'replayed'=>true];
    }
    $payment=$db->lastInsertId();
    foreach ($parts as $id=>$cents) {
        cashQuery($db,'SELECT document_id FROM acc_documents WHERE document_id=? FOR UPDATE',[$id]);
        $valid=cashQuery($db,'SELECT document_id FROM acc_balances WHERE document_id=? AND kind=? AND party_id=?
            AND transaction_date<=? AND outstanding>=CAST(? AS DECIMAL(24,2))
            AND NOT EXISTS(SELECT 1 FROM acc_cash_events WHERE document_id=? AND effective_date>?)',
            [$id,$kind,$party,$date,cashDecimal($cents),$id,$date])->fetchColumn();
        if (!$valid) throw new DomainException('帳款對象、方向、餘額或日期不符。補登不可早於該帳款最近的收付或沖回。');
        cashQuery($db,'INSERT INTO acc_payment_allocations VALUES(?,?,?)',[$payment,$id,cashDecimal($cents)]);
    }
    return ['payment_id'=>$payment,'replayed'=>false];
}

function cashReverse(PDO $db,array $input): array
{
    $id=cashId($input['payment_id']??null);
    $operator=accountingText($input['operator']??null,80,'操作人');
    $approver=accountingText($input['approver']??null,80,'模擬核准人');
    $reason=accountingText($input['reason']??null,500,'沖回原因');
    if (!cashQuery($db,'SELECT payment_id FROM acc_payments WHERE payment_id=? FOR UPDATE',[$id])->fetchColumn()
        || cashQuery($db,'SELECT reversal_id FROM acc_payment_reversals WHERE payment_id=?',[$id])->fetchColumn())
        throw new DomainException('付款不存在或已沖回。');
    $ids=cashQuery($db,'SELECT document_id FROM acc_payment_allocations WHERE payment_id=? ORDER BY document_id',[$id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $doc) cashQuery($db,'SELECT document_id FROM acc_documents WHERE document_id=? FOR UPDATE',[$doc]);
    cashQuery($db,'INSERT INTO acc_payment_reversals(payment_id,reversal_date,operator_label,approver_label,reason) VALUES(?,?,?,?,?)',
        [$id,cashToday(),$operator,$approver,$reason]);
    return ['reversal_id'=>$db->lastInsertId(),'payment_id'=>$id];
}

function cashBalanceFilter(array $input): array
{
    $kind=cashKind($input['kind']??null);
    $where=['d.kind=?'];
    $params=[$kind];
    foreach (['party'=>'party_id','status'=>'status'] as $key=>$column) {
        $value=accountingText($input[$key]??null,24,$key,false);
        if ($value==='') continue;
        if ($key==='status' && !in_array($value,['unpaid','partial','settled'],true)) throw new DomainException('付款狀態無效。');
        $where[]="d.$column=?";
        $params[]=$value;
    }
    $search=accountingText($input['search']??null,100,'對象搜尋',false);
    if ($search!=='') {
        $where[]="LOCATE(LOWER(?), LOWER(CONCAT(d.party_name,' ',d.party_id)))>0";
        $params[]=$search;
    }
    $dates=[];
    foreach (['from'=>'>=','to'=>'<='] as $key=>$operator) {
        if (!isset($input[$key]) || $input[$key]==='') continue;
        $dates[$key]=accountingRangeDate($input[$key])->format('Y-m-d');
        $where[]="d.transaction_date$operator?";
        $params[]=$dates[$key];
    }
    if (isset($dates['from'],$dates['to']) && $dates['from']>$dates['to']) throw new DomainException('起始日不得晚於結束日。');
    return [implode(' AND ',$where),$params];
}

function cashEventQuery(PDO $db,string $where,array $params): PDOStatement
{
    return cashQuery($db,"SELECT e.*,d.kind,d.party_id,d.party_name,d.receipt_id,d.shipment_order_id,p.method,p.amount AS payment_total,p.note,p.entry_reason,
        IF(e.event_type='payment',p.operator_label,r.operator_label) AS operator_label,
        IF(e.event_type='payment',p.recorded_at,r.recorded_at) AS recorded_utc,
        IF(e.event_type='reversal',r.reason,NULL) AS reversal_reason, r.approver_label,r.reversal_id
        FROM acc_cash_events e JOIN acc_balances d USING(document_id) JOIN acc_payments p USING(payment_id)
        LEFT JOIN acc_payment_reversals r USING(payment_id)
        WHERE $where ORDER BY e.effective_date,e.payment_id,e.event_type,e.document_id",$params);
}

function cashRead(PDO $db,array $input): array
{
    $kind=cashKind($input['kind']??null);
    $party=accountingText($input['party']??null,24,'對象',false);
    $month=$input['month']??substr(cashToday(),0,7);
    if (!is_string($month)) throw new DomainException('月份無效。');
    $start=accountingRangeDate($month.'-01');
    $statement=($input['action']??'')==='statement';
    [$where,$params]=cashBalanceFilter($input);
    if ($statement) {
        $where.=' AND d.transaction_date>=? AND d.transaction_date<?';
        array_push($params,$start->format('Y-m-d'),$start->modify('+1 month')->format('Y-m-d'));
    }
    $from=$start->format('Y-m-d');
    $until=$start->modify('+1 month')->format('Y-m-d');
    $parties=cashQuery($db,'SELECT DISTINCT party_id,party_name FROM acc_balances WHERE kind=? ORDER BY party_name',[$kind])->fetchAll();
    $summaryOnly=($input['action']??'')==='cash-summary';
    $docs=$summaryOnly?[]:cashQuery($db,"SELECT document_id,transaction_date,party_id,party_name,COALESCE(receipt_id,shipment_order_id) AS source,
        total_amount,paid,outstanding,status FROM acc_balances d WHERE $where ORDER BY transaction_date,document_id",$params)->fetchAll();
    $eventWhere=$where;
    $eventParams=$params;
    if ($statement) {
        // An earlier invoice can receive payment this month.
        $eventWhere='d.kind=? AND d.party_id=? AND e.effective_date>=? AND e.effective_date<?';
        $eventParams=[$kind,$party,$from,$until];
    }
    $summary=cashPeriodSummary($db,$kind,$party,$from,$until);
    return ['today'=>cashToday(),'month'=>$month,'parties'=>accountingPartyRows($parties),'documents'=>accountingPartyRows($docs),'summary'=>$summary,
        'generated_at'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei')))->format('Y-m-d H:i:s'),
        'provisional'=>$start->modify('last day of this month')->format('Y-m-d')>=cashToday(),
        'events'=>$summaryOnly || ($statement && $party==='')?[]:accountingPartyRows(cashEventQuery($db,$eventWhere,$eventParams)->fetchAll())];
}

function cashPeriodSummary(PDO $db,string $kind,string $party,string $from,string $until): array
{
    return cashQuery($db,"SELECT COALESCE(SUM(IF(dt<?,movement,0)),0) opening,
      COALESCE(SUM(IF(dt>=? AND dt<? AND typ='document',movement,0)),0) charges,
      COALESCE(-SUM(IF(dt>=? AND dt<? AND typ='payment',movement,0)),0) payments,
      COALESCE(SUM(IF(dt>=? AND dt<? AND typ='reversal',movement,0)),0) reversals,
      COALESCE(SUM(IF(dt<?,movement,0)),0) closing,COALESCE(SUM(movement),0) current_balance
      FROM (SELECT document_id,transaction_date dt,'document' typ,total_amount movement FROM acc_documents
        UNION ALL SELECT document_id,effective_date,event_type,-applied FROM acc_cash_events) movements
      JOIN acc_documents d USING(document_id) WHERE d.kind=? AND (?='' OR COALESCE(d.customer_id,d.supplier_id)=?)",
      [$from,$from,$until,$from,$until,$from,$until,$until,$kind,$party,$party])->fetch();
}
