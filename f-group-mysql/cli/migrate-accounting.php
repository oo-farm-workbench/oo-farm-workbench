<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
if(!is_file($root.'/public/workbench-bootstrap.php'))$root='/srv/workbench';
require_once $root.'/public/workbench-bootstrap.php';
require_once $root.'/lib/accounting.php';
require_once $root.'/lib/accounting-migrations.php';

$mode=$argv[1]??'';
$schema=$argv[2]??'';
if(count($argv)!==3||!in_array($mode,['status','apply'],true)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema)){
    fwrite(STDERR,"Usage: php migrate-accounting.php status|apply <expected-schema>\n");
    exit(2);
}
try{
    $db=connectFarmDatabase();
    if($db->query('SELECT DATABASE()')->fetchColumn()!==$schema)throw new RuntimeException('Target schema mismatch.');
    $files=accountingMigrationFiles($root);
    $rows=$mode==='apply'?accountingMigrate($db,$schema,$files):accountingMigrationRows($db);
    foreach($files as $name=>$file)echo $name.' '.($rows[$name]['state']??'pending').' '.$file['sha'].PHP_EOL;
    accountingMigrationValidate($files,$rows);
}catch(PDOException $e){
    fwrite(STDERR,"Migration SQL failed. Use status and inspect the schema before retrying. SQLSTATE ".$e->getCode().PHP_EOL);
    exit(1);
}catch(Throwable $e){
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
