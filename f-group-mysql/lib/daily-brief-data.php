<?php
declare(strict_types=1);
require_once __DIR__.'/inbox-filter.php';
require_once __DIR__.'/line-customer.php';
require_once dirname(__DIR__).'/public/voice-order-fields.php';

const BRIEF_RANKS=['優先處理','今日處理','待確認','一般待辦'];

/** The caller supplies the server-side scope. Never take a scope or assignment from a request. */
function briefHistoricalSeed(string $source,string $id): bool
{
    if(preg_match('/^SRC-HIST-([0-9]{4})$/D',$source,$m))
        return $id==='ORD-'.$m[1] && (int)$m[1]>=1 && (int)$m[1]<=240;
    return preg_match('/^SRC-NEEDS-(C[0-9]{2})$/D',$source,$m)===1
        && $id==='ORD-NEEDS-'.$m[1] && (int)substr($m[1],1)>=21 && (int)substr($m[1],1)<=70;
}

function briefPlan(array $records,string $today,array $scope): array
{
    $tasks=[];
    foreach($records as $row){
        $key=$row['key'];
        if(!empty($row['seed']) && empty($scope['history']))continue;
        if(!in_array($row['area'],$scope['areas'],true) ||
            (isset($scope['keys'])&&!in_array($key,$scope['keys'],true)))continue;
        if(!in_array($row['status'],['pending','reserved','failed','retry','manual','short','ready','draft','completed_review_needed','unread','processing'],true))continue;
        if(isset($tasks[$key])){
            if($tasks[$key]['source']!==$row['source'] || $tasks[$key]['status']!==$row['status'])
                throw new LogicException('Conflicting task identities');
            continue;
        }
        $tasks[$key]=$row;
    }
    $stock=briefShortages($tasks);
    foreach($tasks as $key=>$row){
        if(isset($stock['affected'][$key])){
            $row['kind']='shortage';
            $row['blocked']=true;
        }
        $date=$row['due']??null;
        $due=$date!==null && $date<=$today;
        $hold=!empty($row['blocked']);
        $unknown=!empty($row['missing']);
        $rank=($due&&($hold||$date<$today))?0:($due?1:($unknown?2:3));
        $reason=match(true){
            $rank===0&&$hold=>'交貨日已到，仍有阻礙',
            $rank===0=>'已過交貨日，尚未完成',
            $rank===1=>'今天交貨',
            $rank===2=>'需人工釐清',
            default=>'尚待處理',
        };
        $tasks[$key]=$row+['rank'=>BRIEF_RANKS[$rank],'reason'=>$reason,'due'=>null,
            'owner'=>null,'lines'=>[],'notes'=>[]];
    }
    ksort($tasks);
    $ordered=array_values($tasks);
    usort($ordered,static fn($a,$b)=>[array_search($a['rank'],BRIEF_RANKS),$a['due']??'9999',$a['key']]
        <=>[array_search($b['rank'],BRIEF_RANKS),$b['due']??'9999',$b['key']]);
    $current=array_values(array_filter($ordered,static fn($task)=>empty($task['seed'])));
    $historical=array_values(array_filter($ordered,static fn($task)=>!empty($task['seed'])));
    $currentShortages=array_values(array_filter($stock['items'],static fn($item)=>$item['scenario']==='current'));
    $currentGroups=briefCategories($current);
    $historyGroups=briefCategories($historical,'H');
    $currentScope=$scope;
    if(array_key_exists('history',$currentScope))$currentScope['history']=false;
    return ['date'=>$today,'tasks'=>array_merge($current,$historical),'shortages'=>$stock['items'],
        'groups'=>array_merge($currentGroups,$historyGroups),'statistics'=>briefStatistics($ordered,$today),
        'currentStatistics'=>briefStatistics($current,$today),
        'aiDigest'=>hash('sha256',json_encode([$today,$currentScope,$current,$currentShortages],JSON_THROW_ON_ERROR)),
        'digest'=>hash('sha256',json_encode([$today,$scope,$ordered,$stock['items']],JSON_THROW_ON_ERROR))];
}

/** Compare aggregate demand with one availability value per SKU and scenario. */
function briefShortages(array $tasks): array
{
    $pools=[];
    foreach($tasks as $key=>$task){
        if($task['status']!=='pending')continue;
        $scenario=empty($task['seed'])?'current':'historical';
        foreach($task['demand']??[] as $line){
            $pool=&$pools[$scenario][$line['sku']];
            $pool??=$line+['demand'=>0,'members'=>[],'consistent'=>true,'scenario'=>$scenario];
            $pool['demand']+=$line['grams'];
            $pool['members'][$key]=true;
            $pool['consistent']=$pool['consistent'] && $line['available']===$pool['available'];
            unset($pool);
        }
    }
    $items=[];$affected=[];
    foreach($pools as $products){
        foreach($products as $p){
            $gap=$p['consistent']?max(0,$p['demand']-max(0,$p['available'])):null;
            if($gap===0)continue;
            $members=array_keys($p['members']);
            $items[]=['sku'=>$p['sku'],'name'=>$p['name'],'spec'=>$p['spec'],'demand'=>$p['demand'],
                'available'=>$p['consistent']?$p['available']:null,'gap'=>$gap,'members'=>$members,
                'scenario'=>$p['scenario']];
            if($gap!==null)$affected+=$p['members'];
        }
    }
    return ['items'=>$items,'affected'=>$affected];
}

function briefCategories(array $tasks,string $prefix='G'): array
{
    $groups=[];
    foreach($tasks as $task){
        $historical=!empty($task['seed']);
        $key=$task['rank'].'/'.$task['kind'].'/'.(int)$historical;
        $group=&$groups[$key];
        $group??=['id'=>$prefix.(count($groups)+1),'members'=>[],'rank'=>$task['rank'],'kind'=>$task['kind'],
            'historical'=>$historical,'channels'=>[],'reasons'=>[],'notes'=>[]];
        $group['members'][]=$task['key'];
        $channel=$task['channel'];
        $group['channels'][$channel]=($group['channels'][$channel]??0)+1;
        $group['reasons'][$task['reason']]=true;
        foreach($task['notes'] as $note)$group['notes'][$note]=true;
        unset($group);
    }
    return array_map(static function($group){
        $group['count']=count($group['members']);
        $group['notes']=array_map('strval',array_keys($group['notes']));
        $group['reasons']=array_keys($group['reasons']);
        return $group;
    },array_values($groups));
}

function briefStatistics(array $tasks,string $today): array
{
    $statistics=['total'=>count($tasks),'pending'=>0,'reserved'=>0,'due'=>0,'stock'=>0,
        'current'=>['count'=>0,'ranks'=>[]],'historical'=>['count'=>0,'ranks'=>[]]];
    foreach($tasks as $task){
        $scenario=empty($task['seed'])?'current':'historical';
        $rank=$task['rank'];
        $statistics[$scenario]['count']++;
        $statistics[$scenario]['ranks'][$rank]=($statistics[$scenario]['ranks'][$rank]??0)+1;
        if($task['area']==='orders'&&$task['status']==='pending')$statistics['pending']++;
        if($task['status']==='reserved'){
            $statistics['reserved']++;
            if($task['due']!==null&&$task['due']<=$today)$statistics['due']++;
        }
        if($task['kind']==='stock')$statistics['stock']++;
    }
    return $statistics;
}

function briefRead(PDO $db,string $today,array $scope): array
{
    $db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    try{
        $rows=briefCollect($db);
        $productNames=$db->query('SELECT DISTINCT name FROM products ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    $plan=briefPlan($rows,$today,$scope);
    $plan['narrativeProductNames']=$productNames;
    $catalogDigest=json_encode($productNames,JSON_THROW_ON_ERROR);
    $plan['digest']=hash('sha256',$plan['digest'].$catalogDigest);
    $plan['aiDigest']=hash('sha256',$plan['aiDigest'].$catalogDigest);
    return $plan;
}

function briefReviewedFax(array $row): bool
{
    return $row['review_status']==='ready' && ($row['source_type']==='MANUAL'
        || ($row['source_type']==='AI' && $row['source_attempt_no']!==null
        && $row['source_attempt_no']===$row['attempt_no']));
}

function briefCollect(PDO $db): array
{
    $query=static fn(string $sql)=>$db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $rows=[];$known=[];
    $products=$query("SELECT p.sku_id,p.name,p.source_unit,p.conversion_mode,p.kg_per_unit,p.specification,
        a.available_kg, a.available_kg<IF(p.conversion_mode='fixed' AND p.kg_per_unit>0,p.kg_per_unit,1) shortage
        FROM products p JOIN inventory_availability a USING(sku_id) ORDER BY p.sku_id");
    $catalog=array_column($products,null,'sku_id');
    foreach($products as $p){
        if(!$p['shortage'])continue;
        $id=$p['sku_id'];
        $rows[]=['key'=>'stock/'.$id,'area'=>'stock','source'=>$id,'channel'=>'庫存','status'=>'short',
            'role'=>'倉管','kind'=>'stock','notes'=>[$p['name'].' · '.$p['specification'],'可用 '.$p['available_kg'].' kg，不足一個庫存單位']];
    }
    $lines=[];
    foreach($query("SELECT l.order_id,l.line_no,l.sku_id,l.quantity,l.quantity_kg
        FROM order_lines l JOIN orders o USING(order_id)
        WHERE o.status IN ('pending','reserved') ORDER BY l.order_id,l.line_no") as $l){
        $lines[$l['order_id']][]=$l;
    }
    foreach($query("SELECT o.order_id,o.source_id,o.channel,o.status,o.delivery_date,o.customer_id,
        f.fax_id,f.review_revision_no,n.status notification,i.unsent_at
        FROM orders o LEFT JOIN fax_order_links f USING(order_id)
        LEFT JOIN order_notifications n ON n.source_id=o.source_id LEFT JOIN line_inbox i ON i.source_id=o.source_id") as $o){
        $id=$o['order_id'];$source=$o['source_id'];$known[$source]=$o;
        if(!in_array($o['status'],['pending','reserved'],true))continue;
        $ship=$o['status']==='reserved';
        $notes=[];$items=[];$demand=[];
        foreach($lines[$id]??[] as $line){
            $sku=$line['sku_id'];$product=$catalog[$sku]??null;
            if(!$ship && $product && (float)$line['quantity_kg']>0){
                $demand[]=['sku'=>$sku,'name'=>$product['name'],'spec'=>$product['specification'],
                    'grams'=>(int)round((float)$line['quantity_kg']*1000),
                    'available'=>(int)round((float)$product['available_kg']*1000)];
            }
            if(!$product||$line['quantity']<=0||$line['quantity_kg']<=0)$notes[]='商品或數量待確認';
            $items[]=$sku.' '.($product['name']??'').' × '.$line['quantity'].($product['source_unit']??'').' / '.$line['quantity_kg'].' kg';
        }
        if(!$items)$notes[]='缺少明細';
        if(!$o['customer_id'])$notes[]='客戶待核對';
        if(!$o['delivery_date'])$notes[]='交期待確認';
        if($o['unsent_at'])$notes[]='原訊息已收回，需釐清';
        if($o['notification']==='failed')$notes[]='通知失敗';
        $missing=(bool)$notes;
        $rows[]=['key'=>'order/'.$id,'area'=>'orders','source'=>$source,'order'=>$id,'channel'=>$o['channel'],
            'status'=>$o['status'],'due'=>$o['delivery_date'],'fax'=>$o['fax_id'],'revision'=>$o['review_revision_no'],
            'role'=>$ship?'倉管':'接單','kind'=>$missing?'check':($ship?'pick':'review'),
            'missing'=>$missing,'blocked'=>(bool)$notes,'notes'=>$notes,'lines'=>$items,'demand'=>$demand,
            'seed'=>briefHistoricalSeed($source,$id)];
    }
    // Inbox entries without orders only. Exclude suppressed, withdrawn and terminal sources.
    $customers=$query('SELECT customer_id,display_name FROM customers');
    $keywords=inboxFilterKeywords($db);$kept=inboxFilterKept($db);
    $links=array_column($query('SELECT sender_code,customer_id FROM line_customer_links'),'customer_id','sender_code');
    $inbox=$query("SELECT source_id,sender_code,raw_text,DATE(received_at) call_date,'LINE' channel FROM line_inbox
        WHERE dismissed_at IS NULL AND unsent_at IS NULL");
    $phone=$query("SELECT i.source_id,i.raw_text,i.call_date,i.customer_id,i.sku_id,i.quantity,i.source_unit,
        i.weight_kg,i.delivery_date,a.sender_code,IF(a.sender_code IS NULL,'PHONE','LINE 語音') channel
        FROM phone_inbox i LEFT JOIN line_audio_jobs a ON a.source_id=i.source_id AND a.status='done'
        WHERE i.dismissed_at IS NULL");
    foreach(array_merge($inbox,$phone) as $s){
        $id=$s['source_id'];if(isset($known[$id]))continue;
        $fields=extractVoiceOrder($s['raw_text'],new DateTimeImmutable($s['call_date']),$customers,$products);
        $s['customer_id']??=$fields['customer_id'];
        $s=lineCustomerApplyLink($s,$links);
        $s['lines']=empty($s['sku_id'])?$fields['lines']:[$s];
        if(!inboxFilterSplit([$s],$s['channel'],$keywords,$kept,[],['customers'=>$customers,'products'=>$products])[0])continue;
        $due=$s['delivery_date']??$fields['delivery_date'];
        $notes=[];$items=[];
        if(!$s['customer_id']||isset($s['customer_link_conflict']))$notes[]='客戶待核對';
        if(!$due)$notes[]='交期待確認';
        if(!$s['lines'])$notes[]='缺少明細';
        foreach($s['lines'] as $l){
            $p=$catalog[$l['sku_id']]??null;
            if(!$p)$notes[]='商品待確認';
            if(!(($l['quantity']??0)>0))$notes[]='訂購數量待確認';
            if($p && ($l['source_unit']??null)!==$p['source_unit'])$notes[]='交易單位與主檔不符';
            if($p && $p['conversion_mode']==='actual_weight' && !(($l['weight_kg']??0)>0))$notes[]='實重待確認';
            $items[]=($l['sku_id']??'待確認').' × '.($l['quantity']??'待確認').($l['source_unit']??'');
        }
        $rows[]=['key'=>'inbox/'.$id,'source'=>$id,'area'=>'orders','channel'=>$s['channel'],'role'=>'接單',
            'kind'=>$notes?'check':'review','status'=>'pending','due'=>$due,'lines'=>$items,
            'missing'=>(bool)$notes,'blocked'=>(bool)$notes,'notes'=>array_values(array_unique($notes))];
    }
    // Read the same local demonstration sources as the workbench. Never execute JS.
    $seed=file_get_contents(dirname(__DIR__).'/public/seed.js');
    $demo=json_decode(rtrim(substr($seed,strpos($seed,'=')+1)," ;\r\n\t"),true,128,JSON_THROW_ON_ERROR)[1]['sources'];
    $hidden=array_column($query('SELECT source_id FROM demo_dismissed'),'source_id');
    foreach($demo as $i=>$s){
        $source=$s['source_id'];$amend=$source==='SRC-DEMO-02';$order=$known[$amend?'SRC-DEMO-01':$source]??null;
        if(in_array($source,$hidden,true)||($order && !($amend&&$order['status']==='reserved'&&$order['channel']!=='PHONE')))continue;
        $rows[]=['key'=>'demo/'.$source,'area'=>'orders','source'=>$source,'channel'=>$s['channel'].' 示範',
            'kind'=>'check','status'=>'pending','role'=>'接單','missing'=>true,'notes'=>['示範來源，請核對原文']];
    }
    foreach($query("SELECT d.fax_id,d.source_id,r.status,r.error_code,r.attempt_no,v.review_status,v.revision_no,v.source_attempt_no,v.source_type
        FROM fax_documents d LEFT JOIN fax_order_links o USING(fax_id)
        LEFT JOIN fax_extraction_runs r ON r.fax_id=d.fax_id AND r.attempt_no=(SELECT MAX(attempt_no) FROM fax_extraction_runs WHERE fax_id=d.fax_id)
        LEFT JOIN fax_review_revisions v ON v.fax_id=d.fax_id AND v.revision_no=(SELECT MAX(revision_no) FROM fax_review_revisions WHERE fax_id=d.fax_id)
        WHERE o.order_id IS NULL AND d.order_id IS NULL") as $f){
        if(isset($known[$f['source_id']]))continue;
        $ready=briefReviewedFax($f);
        $failed=$f['status']==='failed'&&!$ready;
        $failure=match($f['error_code']){
            'timeout'=>'傳真辨識逾時',
            'invalid_response','invalid_extraction'=>'辨識內容格式無效',
            'provider_unavailable'=>'辨識服務暫不可用',
            'provider_quota','local_quota'=>'辨識請求額度不足',
            default=>'辨識失敗原因待確認',
        };
        $rows[]=['key'=>'fax/'.$f['fax_id'],'fax'=>$f['fax_id'],'source'=>$f['source_id'],'channel'=>'FAX',
            'area'=>'orders','role'=>'接單','kind'=>$ready?'create':($failed?'recognition':'check'),
            'status'=>$ready?'ready':($failed?'failed':($f['review_status']?'draft':($f['status']==='completed'?'completed_review_needed':($f['status']??'unread')))),
            'missing'=>!$ready,'revision'=>$f['revision_no'],'attempt'=>$f['attempt_no'],
            'notes'=>[$ready?'已核對，待建單':($failed?$failure.'，可依原件人工接續':'請對照原件核對欄位')]];
    }
    foreach([
        'audio'=>"SELECT j.source_id ref,j.status FROM line_audio_jobs j WHERE j.status IN ('failed','retry') AND NOT EXISTS (SELECT 1 FROM phone_inbox p WHERE p.source_id=j.source_id)",
        'file'=>"SELECT message_id ref,status FROM line_file_jobs WHERE status IN ('failed','retry') AND fax_id IS NULL",
        'binding'=>"SELECT sender_code ref,status FROM line_customer_pending WHERE status='manual'",
        'broadcast'=>"SELECT id ref,status FROM line_broadcasts WHERE status='failed'"
    ] as $kind=>$sql){
        foreach($query($sql) as $j){
            $id=(string)$j['ref'];
            if($kind==='audio'&&isset($known[$id]))continue;
            $rows[]=['key'=>$kind.'/'.$id,'source'=>$id,'channel'=>'LINE','status'=>$j['status'],'area'=>'exceptions',
                'kind'=>$kind,'role'=>$kind==='broadcast'?'主管':'接單','missing'=>true];
        }
    }
    return $rows;
}
