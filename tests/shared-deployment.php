<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/f-group-mysql/public/workbench-bootstrap.php';
require_once dirname(__DIR__).'/f-group-mysql/lib/daily-brief-deployment.php';
require_once dirname(__DIR__).'/f-group-mysql/lib/fax-recognition.php';
require_once dirname(__DIR__).'/f-group-mysql/lib/daily-brief-ai.php';

function expectDeployment(bool $condition,string $description): void
{
    if(!$condition)throw new RuntimeException($description);
    echo "PASS ".$description.PHP_EOL;
}

function expectAiError(callable $fn,string $reason): bool
{
    try{$fn();return false;}
    catch(FarmAiException $e){return $e->reason===$reason;}
}

$private=sys_get_temp_dir().'/workbench-acc8b-'.bin2hex(random_bytes(8));
mkdir($private,0700);
mkdir($private.'/oo-farm-ai-private',0700);
$config=$private.'/ai.php';
copy(dirname(__DIR__).'/docker/oo-farm-ai-config.php',$config);
putenv('OO_FARM_AI_CONFIG='.$config);
foreach(['OO_FARM_GEMINI_API_KEY','OO_FARM_S3_ENDPOINT','OO_FARM_S3_BUCKET','OO_FARM_S3_ACCESS_KEY','OO_FARM_S3_SECRET_KEY'] as $name)putenv($name);
expectDeployment(expectAiError(fn()=>FarmAiClient::fromConfig('gemini-3.5-flash-lite',$config,true),'online_disabled'),
    'shared config without key fails closed');
$original=faxStorageDirectory();
$bytes='synthetic storage fixture';
$hash=hash('sha256',$bytes);
file_put_contents($original.'/'.$hash,$bytes);
expectDeployment(!faxObjectStorageEnabled()&&faxOriginal(['storage_key'=>$hash,'sha256'=>$hash,'byte_size'=>strlen($bytes)])===$bytes,
    'no MinIO uses initialized private local directory');
putenv('OO_FARM_S3_ENDPOINT=http://127.0.0.1:1');
putenv('OO_FARM_S3_BUCKET=deployment-test');
putenv('OO_FARM_S3_ACCESS_KEY=synthetic-fixture');
putenv('OO_FARM_S3_SECRET_KEY=synthetic-fixture');
try{
    faxOriginal(['storage_key'=>$hash,'sha256'=>$hash,'byte_size'=>strlen($bytes)]);
    throw new RuntimeException('Unavailable object service must return a storage error');
}catch(FaxException $e){
    expectDeployment($e->reason==='storage_unavailable'&&file_get_contents($original.'/'.$hash)===$bytes,
        'unavailable MinIO signals 503 and preserves local fixture');
}
putenv('OO_FARM_GEMINI_API_KEY=synthetic-test-value-only');
putenv('OO_FARM_AI_REQUESTS_PER_MINUTE=3');
putenv('OO_FARM_AI_REQUESTS_PER_DAY=25');
putenv('OO_FARM_DAILY_BRIEF_FAX_RESERVE_PER_DAY=5');
$brief=FarmAiClient::fromConfig('gemini-3.5-flash-lite',$config,true);
$fax=FarmAiClient::fromConfig();
expectDeployment($brief->model()===$fax->model(),'both features load the same environment config');
$reserve=new ReflectionMethod(FarmAiClient::class,'reserveRequest');
$reserve->invoke($brief);
$reserve->invoke($brief);
expectDeployment(expectAiError(fn()=>$reserve->invoke($brief),'local_quota'),'daily brief preserves a minute slot');
$reserve->invoke($fax);
expectDeployment(expectAiError(fn()=>$reserve->invoke($fax),'local_quota'),'fax and summary share minute ledger');
$path=dirname($original).'/rate-limit.json';
$featurePath=dirname($original).'/daily-brief-rate-limit.json';
$hour=(new DateTimeImmutable('now',new DateTimeZone('America/Los_Angeles')))->setTime(0,0)->getTimestamp();
$earlier=max($hour,time()-120);
file_put_contents($featurePath,json_encode(array_fill(0,20,$earlier)));
file_put_contents($path,json_encode(array_fill(0,20,$earlier)));
expectDeployment(expectAiError(fn()=>$reserve->invoke($brief),'local_quota'),'daily brief daily cap preserves fax budget');
$reserve->invoke($fax);
expectDeployment(count(json_decode(file_get_contents($path),true))===21,'fax retains its daily reservation');
putenv('OO_FARM_ACCOUNTING_ENABLED=0');
putenv('OO_FARM_LOCAL_HOST=workbench.test');
putenv('OO_FARM_DAILY_BRIEF_ENABLED=1');
putenv('OO_FARM_DAILY_BRIEF_SCHEMA=group_schema');
$gatewayToken=str_repeat('fixture-',5);
putenv('OO_FARM_ACCOUNTING_GATEWAY_TOKEN='.$gatewayToken);
$_SERVER=['HTTP_HOST'=>'workbench.test','REMOTE_ADDR'=>'192.0.2.7','REQUEST_METHOD'=>'GET'];
expectDeployment(dailyBriefAccess()===null,'host and environment alone cannot authorize daily brief');
$_SERVER['HTTP_X_OO_FARM_ACCOUNTING_GATEWAY']=$gatewayToken;
expectDeployment(dailyBriefAccess()===null,'gateway credential without authenticated scope denied');
$_SERVER['HTTP_X_OO_FARM_STAFF_ID']='fixture-user';
$_SERVER['HTTP_X_OO_FARM_DAILY_BRIEF_ACCESS']='1';
expectDeployment(dailyBriefAccess()===['schema'=>'group_schema','local'=>false,'subject'=>'staff:fixture-user'],
    'gateway role and staff scope use configured schema independently of accounting');
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_ORIGIN']='https://different.test';
expectDeployment(dailyBriefAccess()===null,'cross-origin generation denied');
$_SERVER['HTTP_ORIGIN']='http://workbench.test';
expectDeployment(dailyBriefAccess()!==null,'same-origin authenticated generation admitted');
putenv('OO_FARM_DAILY_BRIEF_ENABLED=0');
expectDeployment(dailyBriefAccess()===null,'feature switch overrides gateway access');
