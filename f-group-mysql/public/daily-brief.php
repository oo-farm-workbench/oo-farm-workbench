<?php
declare(strict_types=1);
require_once __DIR__.'/workbench-bootstrap.php';
require_once dirname(__DIR__).'/lib/daily-brief-data.php';
require_once dirname(__DIR__).'/lib/daily-brief-ai.php';
require_once dirname(__DIR__).'/lib/daily-brief-deployment.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function briefFail(int $status,string $message): never {
    http_response_code($status);
    echo json_encode(['error'=>$message],JSON_UNESCAPED_UNICODE);
    exit;
}
try{
    $access=dailyBriefAccess();
    if($access===null)briefFail(403,'此工作台未開放每天的工作摘要。');
    $method=$_SERVER['REQUEST_METHOD'];
    if(!in_array($method,['GET','POST'],true))briefFail(405,'不支援此操作。');
    $history=$_GET['history']??'0';
    if(array_diff(array_keys($_GET),['history'])||!in_array($history,['0','1'],true))briefFail(400,'不接受外部範圍設定。');
    $db=connectFarmDatabase();
    if($db->query('SELECT DATABASE()')->fetchColumn()!==$access['schema'])
        briefFail(403,'本環境未開放。');
    $scope=['history'=>$history==='1','subject'=>$access['subject'],'areas'=>['orders','stock','exceptions']];
    $today=static fn()=> (new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei')))->format('Y-m-d');
    $plan=briefRead($db,$today(),$scope);
    $client=null;
    try{
        $settings=dailyBriefClientSettings($access);
        $client=FarmAiClient::fromConfig('gemini-3.5-flash-lite',$settings['file'],$settings['shared']);
    }catch(FarmAiException $e){
        // Rules and authorized source records stay available without a usable API key.
    }
    $enabled=$client!==null;
    $hasCurrent=$plan['currentStatistics']['total']>0;
    $result=['state'=>$hasCurrent?($enabled?'ready':'disabled'):'empty'];
    if($method==='POST'&&$hasCurrent){
        if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')briefFail(415,'需要 JSON。');
        $in=json_decode(file_get_contents('php://input',false,null,0,1025),true);
        if(!is_array($in)||array_diff(array_keys($in),['digest','redo'])||!is_bool($in['redo']??null))
            briefFail(400,'摘要請求格式錯誤。');
        if(($in['digest']??null)!==$plan['aiDigest'])$result=['state'=>'stale'];
        elseif($enabled){
            try{
                $private=farmAiPrivatePath(dirname($settings['file']).'/oo-farm-ai-private');
                $result=briefGenerate($client,$plan,$private,$in['redo']);
                $latest=briefRead($db,$today(),$scope);
                if($latest['aiDigest']!==$plan['aiDigest'])$result=['state'=>'stale'];
                $plan=$latest;
            }catch(FarmAiException $e){
                $result=['state'=>'fallback','reason'=>$e->reason];
            }catch(Throwable $e){
                $result=['state'=>'fallback','reason'=>'unavailable'];
            }
        }
    }
    unset($plan['narrativeProductNames']);
    echo json_encode($plan+$result+['enabled'=>$enabled],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
    error_log('Daily brief unavailable: '.get_class($e).' '.(int)$e->getCode());
    briefFail(500,'無法取得待辦資料，請稍後再試。');
}
