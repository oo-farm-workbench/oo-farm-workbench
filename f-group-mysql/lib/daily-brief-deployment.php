<?php
declare(strict_types=1);

/**
 * The private gateway authenticates staff, authorizes every included workbench
 * area, and replaces these headers. The application trusts no browser identity.
 */
function dailyBriefAccess(): ?array
{
    if(!isLocalWorkbenchRequest())return null;
    $mode=getenv('OO_FARM_DAILY_BRIEF_ENABLED');
    if($mode==='1'){
        $schema=(string)getenv('OO_FARM_DAILY_BRIEF_SCHEMA');
        $token=(string)getenv('OO_FARM_ACCOUNTING_GATEWAY_TOKEN');
        $subject=$_SERVER['HTTP_X_OO_FARM_STAFF_ID']??'';
        if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema)||strlen($token)<32
            ||!hash_equals($token,$_SERVER['HTTP_X_OO_FARM_ACCOUNTING_GATEWAY']??'')
            ||($_SERVER['HTTP_X_OO_FARM_DAILY_BRIEF_ACCESS']??'')!=='1'
            ||!preg_match('/^[A-Za-z0-9_.:@-]{1,128}$/D',$subject))return null;
        return ['schema'=>$schema,'local'=>false,'subject'=>'staff:'.$subject];
    }
    if($mode!==false&&$mode!=='')return null;
    if(!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)
        ||!preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?$/Di',$_SERVER['HTTP_HOST']??'')
        ||(string)getenv('OO_FARM_ACCOUNTING_SCHEMA')!==''||getenv('OO_FARM_ACCOUNTING_ENABLED')!=='1')return null;
    return ['schema'=>'oo_farm_accounting_integration','local'=>true,'subject'=>'local-demo'];
}

function dailyBriefClientSettings(array $access): array
{
    if(!$access['local'])return ['file'=>farmAiConfigPath(),'shared'=>true];
    $settings=dirname((string)getenv('OO_FARM_AI_CONFIG')).'/daily-brief-e/ai.php';
    if(!is_file($settings)||@file_get_contents(dirname($settings).'/enabled.local')!==BRIEF_VERSION)
        throw new FarmAiException('online_disabled');
    return ['file'=>$settings,'shared'=>false];
}
