<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once dirname(__DIR__).'/f-group-mysql/lib/daily-brief-data.php';
require_once dirname(__DIR__).'/f-group-mysql/lib/daily-brief-ai.php';
function verifyBrief(bool $ok,string $name): void {
    if(!$ok)throw new RuntimeException($name);
    if(!isset($GLOBALS['argv'][1]))echo "PASS $name\n";
}
$day='2026-12-19';
$scope=['subject'=>'synthetic-manager','areas'=>['stock','orders','exceptions']];
$records=[];
foreach([
    ['LINE','L-01','pending','review','2026-12-21'],
    ['LINE','L-02','pending','review','2026-12-21'],
    ['PHONE','P-01','pending','check',null],
    ['FAX','F-01','pending','review','2026-12-20'],
    ['FAX','F-02','pending','shortage',$day],
    ['LINE','L-03','reserved','pick',$day],
    ['FAX','F-03','reserved','pick',$day],
    ['庫存','SKU-A','short','stock',null],
    ['庫存','SKU-B','short','stock',null],
    ['FAX','F-04','failed','recognition',null],
] as $i=>[$channel,$source,$status,$kind,$due]){
    $row=['area'=>$kind==='stock'?'stock':'orders','key'=>'synth/'.$source,'channel'=>$channel,'source'=>$source,
        'kind'=>$kind,'due'=>$due,'status'=>$status,'blocked'=>$kind==='shortage','missing'=>in_array($kind,['check','recognition'],true),
        'role'=>in_array($kind,['pick','stock'],true)?'倉管':'接單',
        'owner'=>match($i){0,1=>'示範甲',5,6=>'示範乙',default=>null},
        'notes'=>[match($kind){'shortage'=>'交貨日已到，可用量不足','check'=>'數量待確認','recognition'=>'辨識失敗',
            'stock'=>'低於一個庫存單位',default=>'合成測試單據'}],
        'lines'=>$i===6?['SKU-D × 2 袋','SKU-A × 1 箱']:[]];
    $records[]=$row;
}
$manual=['review_status'=>'ready','source_type'=>'MANUAL','attempt_no'=>3,'source_attempt_no'=>null];
verifyBrief(briefReviewedFax($manual),'manual review supersedes failed extraction');
verifyBrief(!briefReviewedFax(['source_type'=>'AI','source_attempt_no'=>2]+$manual),'stale AI review');
verifyBrief(briefReviewedFax(['source_type'=>'AI','source_attempt_no'=>3]+$manual),'current AI review');
$plan=briefPlan($records,$day,$scope);
verifyBrief(count($plan['tasks'])===10,'AC-13 ten records');
foreach($records as $row){
    $match=array_filter($plan['tasks'],fn($t)=>$t['key']===$row['key']);
    verifyBrief(count($match)===1 && !array_diff_assoc(array_intersect_key(current($match),array_flip(['source','status','due','owner'])),
        array_intersect_key($row,array_flip(['source','status','due','owner'])))&&current($match)['lines']===$row['lines'],'source '.$row['source']);
}
verifyBrief(array_count_values(array_column($plan['tasks'],'rank'))===['優先處理'=>1,'今日處理'=>2,'待確認'=>2,'一般待辦'=>5],'rank and fax due');
verifyBrief(briefPlan(array_merge($records,$records),$day,$scope)===$plan,'duplicate sources');
foreach(['cancelled','shipped','completed','unsent','dismissed'] as $status)
    verifyBrief(!briefPlan([['status'=>$status]+$records[0]],$day,$scope)['tasks'],'excluded '.$status);
$restricted=briefPlan($records,$day,['areas'=>['stock'],'subject'=>'warehouse']);
verifyBrief(count($restricted['tasks'])===2,'scope filter');
verifyBrief(briefPlan($records,$day,['keys'=>['synth/L-02']]+$scope)['tasks'][0]['source']==='L-02','specific scope');
verifyBrief(briefPlan($records,$day,['subject'=>'other']+$scope)['digest']!==$plan['digest'],'identity cache');
verifyBrief(briefPlan($records,'2026-12-20',$scope)['digest']!==$plan['digest'],'date cache');
$updated=$records;$updated[0]['owner']='示範乙';
verifyBrief(briefPlan($updated,$day,$scope)['digest']!==$plan['digest'],'assignment cache');
$history=['history'=>true]+$scope;
verifyBrief(briefHistoricalSeed('SRC-HIST-0225','ORD-0225')&&briefHistoricalSeed('SRC-NEEDS-C21','ORD-NEEDS-C21'),'matched seed ids');
verifyBrief(!briefHistoricalSeed('SRC-HIST-0225','ORD-REAL')&&!briefHistoricalSeed('SRC-HIST-0999','ORD-0999'),'ambiguous retained');
$past=[['due'=>'2020-01-01']+$records[0],['seed'=>true]+$records[1]];
verifyBrief(count(briefPlan($past,$day,$scope)['tasks'])===1 && briefPlan($past,$day,$scope)['tasks'][0]['rank']==='優先處理','real past due retained');
verifyBrief(count(briefPlan($past,$day,$history)['tasks'])===2,'include seed');
verifyBrief(briefPlan($records,$day,$history)['digest']!==$plan['digest'],'scope digest even without seeds');
$mock=new class implements FaxRecognitionClient {
    public int $calls=0;
    public bool $fail=false;
    public function provider():string{return 'offline';}
    public function model():string{return 'stub';}
    public function generate(string $instruction,array $parts,?array $schema=null):array{
        $this->calls++;
        if($this->fail)throw new FarmAiException('timeout');
        $text=$parts[0]['text'];
        verifyBrief(!preg_match('/示範甲|SKU-|synth|F-02|members|owner|2026-|secret/',$text),'anonymous groups only');
        $rows=json_decode($text,true,64,JSON_THROW_ON_ERROR);
        return ['json'=>(object)['overview'=>(object)['text'=>'先處理交貨受阻的訂單，再安排後續揀貨。','groupIds'=>[$rows['groups'][0]['id']]],
            'groups'=>array_map(fn($g)=>(object)['id'=>$g['id'],'text'=>'請先確認交期，再看來源資料。'],$rows['groups'])]];
    }
};
$cache=sys_get_temp_dir().'/daily-'.bin2hex(random_bytes(10));mkdir($cache,0700);
$empty=briefPlan([],$day,$scope);
verifyBrief(briefGenerate($mock,$empty,$cache,false)['state']==='empty'&&!$mock->calls,'empty skips provider');
$result=briefGenerate($mock,$plan,$cache,false);
$members=array_merge(...array_column($result['summary'],'members'));
verifyBrief(count($members)===10 && !array_diff(array_column($plan['tasks'],'key'),$members),'exact evidence union');
verifyBrief(briefGenerate($mock,$plan,$cache,true)['state']==='cached' && $mock->calls===1,'rapid repeat cached');
try{briefGenerate($mock,$restricted,$cache,false);throw new Exception('leak');}
catch(FarmAiException $e){verifyBrief($e->reason==='busy','scope cannot reuse cache');}
$valid=json_decode(file_get_contents($cache.'/brief.json'))->output;
foreach(['duplicate','missing','forged','plain string'] as $mode){
    $bad=json_decode(json_encode($valid));
    switch($mode){
      case 'duplicate':$bad->groups[1]=$bad->groups[0];break;
      case 'missing':array_pop($bad->groups);break;
      case 'forged':$bad->groups[0]->id='G99';break;
      default:$bad='先核對交期。';
    }
    try{briefValidate($bad,$plan);throw new Exception($mode);}
    catch(FarmAiException $e){verifyBrief($e->reason==='invalid_brief',$mode);}
}
$bad=json_decode(json_encode($valid));
$bad->overview->groupIds=['G99'];
$partial=briefValidate($bad,$plan);
verifyBrief($partial['partial']&&$partial['overview']===null&&count($partial['summary'])===count($valid->groups),'unknown overview evidence is withheld');
foreach(['<script>','請處理5筆','已有三箱存貨','請補進火星莓','請採購絲瓜','訂單已出貨','請於十二月交貨','金額為伍佰元'] as $unsafe){
    $bad=json_decode(json_encode($valid));
    $bad->groups[0]->text=$unsafe;
    $partial=briefValidate($bad,$plan+['narrativeProductNames'=>['絲瓜']]);
    verifyBrief($partial['partial']&&$partial['overview']===null&&
        !in_array($bad->groups[0]->id,array_column($partial['summary'],'id'),true),'unverified prose is withheld');
}
verifyBrief($plan['statistics']['total']===10&&!preg_match('/[0-9]/u',$result['overview']),'PHP owns the count');

$f2=json_decode(<<<'JSON'
{"overview":"今日總計5筆工作關聯，皆為待確認項目。由於需人工釐清，建議優先處理來源核對，確保資料正確。","groups":[{"id":"G2","text":"請人工核對各管道來源原文，釐清內容以完成後續處理。"}]}
JSON
);
$f2Plan=['groups'=>[['id'=>'G2','members'=>array_slice($members,0,5)]]];
$replay=briefValidate($f2,$f2Plan);
verifyBrief($replay['overview']===null&&$replay['partial']&&count($replay['summary'])===1
    &&$replay['summary'][0]['text']===$f2->groups[0]->text,'actual F-2 overview rejected with independent group retained');
foreach([5,66] as $size){
    $input=[];
    for($i=0;$i<$size;$i++){
        $input[]=['key'=>'large/'.$i,'source'=>'offline-'.$i,'seed'=>$i>=5]+$records[$i%count($records)];
    }
    $view=briefPlan($input,$day,$history);
    $current=briefCurrentPlan($view);
    $answer=(object)['overview'=>(object)['text'=>'先安排當前作業。','groupIds'=>[$current['groups'][0]['id']]],
        'groups'=>array_map(fn($g)=>(object)['id'=>$g['id'],'text'=>'請先看原始單據，再依交貨順序處理。'],$current['groups'])];
    $accepted=briefValidate($answer,$view);
    verifyBrief($view['statistics']['total']===$size&&$view['statistics']['historical']['count']===max($size-5,0)
        &&count(array_merge(...array_column($accepted['summary'],'members')))===5&&!$accepted['partial'],"synthetic scope $size covered");
    $anonymous=briefAnonymousFacts($view);
    verifyBrief(!isset($anonymous['total'],$anonymous['groups'][0]['count'])&&
        !array_key_exists('count',$anonymous['groups'][0]),"scope $size counts stay local");
}
$demand=['sku'=>'X','name'=>'合成小白菜','spec'=>'一袋','grams'=>4000,'available'=>5000];
$a=['demand'=>[$demand,$demand]]+$records[0];
$b=['demand'=>[$demand]]+$records[1];
$with=briefPlan([$a,$b],$day,$scope);
$pool=$with['shortages'][0];
verifyBrief($pool['demand']===12000 && $pool['available']===5000 && $pool['gap']===7000 && count($pool['members'])===2,'shared stock counted once');
verifyBrief(briefPlan([$a,$b],$day,['keys'=>[$b['key']]]+$scope)['shortages']===[],'denied rows cannot affect shortages');
$demo=briefPlan([$a,['seed'=>true]+$b],$day,$history);
verifyBrief(count($demo['shortages'])===1 && $demo['shortages'][0]['scenario']==='current' && $demo['shortages'][0]['gap']===3000,'history separate');
$b['demand'][0]['available']=6000;
verifyBrief(briefPlan([$a,$b],$day,$scope)['shortages'][0]['gap']===null,'conflicting inventory stays unknown');
verifyBrief(briefPlan([$a],$day,$scope)['digest']!==briefPlan([['demand'=>[]]+$a],$day,$scope)['digest'],'inventory change invalidates cache');
$mock->fail=true;
$cached=json_decode(file_get_contents($cache.'/brief.json'));
$cached->created=time()-601;
file_put_contents($cache.'/brief.json',json_encode($cached,JSON_THROW_ON_ERROR));
file_put_contents($cache.'/brief.lock','0');
try{briefGenerate($mock,$plan,$cache,true);throw new Exception('timeout missing');}
catch(FarmAiException $e){verifyBrief($e->reason==='timeout'&&count($plan['tasks'])===10,'failure preserves originals');}
$baseScope=['history'=>false]+$scope;
$withHistory=['history'=>true]+$scope;
$nowPlan=briefPlan([$a],$day,$baseScope);
$mixedPlan=briefPlan([$a,['seed'=>true]+$b],$day,$withHistory);
verifyBrief($nowPlan['aiDigest']===$mixedPlan['aiDigest']&&$nowPlan['digest']!==$mixedPlan['digest'],'history independent cache key');
verifyBrief(briefAnonymousFacts($nowPlan)===briefAnonymousFacts($mixedPlan),'history independent exact model input');
verifyBrief($nowPlan['shortages'][0]['gap']===$mixedPlan['shortages'][0]['gap'],'history leaves current stock gap unchanged');
$histOnly=briefPlan([['seed'=>true]+$a],$day,$withHistory);
$callsBefore=$mock->calls;
verifyBrief(briefGenerate($mock,$histOnly,$cache,false)['state']==='empty'&&$mock->calls===$callsBefore,'historical only does not call model');
$mock->fail=false;
$newCache=sys_get_temp_dir().'/daily-history-'.bin2hex(random_bytes(10));mkdir($newCache,0700);
$sent=briefGenerate($mock,$nowPlan,$newCache,false);
$sentCalls=$mock->calls;
$reused=briefGenerate($mock,$mixedPlan,$newCache,false);
verifyBrief($sent['state']==='generated'&&$reused['state']==='cached'&&$mock->calls===$sentCalls,'history switch reuses live cache');
if(($argv[1]??'')==='--fixture')echo json_encode($plan+['state'=>'test','enabled'=>true]+$result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
