<?php
declare(strict_types=1);

function accountingMigrationFiles(string $root): array
{
    $files=[];
    foreach(['001-price-posting.sql','002-team-price-source.sql','003-settlements.sql'] as $file){
        $name='accounting/'.$file;
        $sql=file_get_contents($root.'/migrations/'.$name);
        if(!is_string($sql)||trim($sql)==='')throw new RuntimeException('Missing migration '.$name);
        $sql=str_replace("\r\n","\n",$sql);
        $files[$name]=['sha'=>hash('sha256',$sql),'sql'=>$sql];
    }
    return $files;
}

function accountingMigrationRows(PDO $db): array
{
    $q=$db->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='acc_schema_migrations'");
    if(!(int)$q->fetchColumn())return [];
    return array_column($db->query('SELECT migration_name, checksum, state FROM acc_schema_migrations')->fetchAll(),null,'migration_name');
}

function accountingMigrationValidate(array $files,array $rows): void
{
    $pending=false;
    foreach($files as $name=>$file){
        if(!isset($rows[$name])){
            $pending=true;
            continue;
        }
        $row=$rows[$name];
        if($pending||$row['state']!=='applied'||!hash_equals($file['sha'],$row['checksum']))
            throw new RuntimeException('Reconcile migration before running: '.$name);
    }
    if(array_diff_key($rows,$files))throw new RuntimeException('Unknown accounting migration in ledger.');
}

function accountingMigrate(PDO $db,string $schema,array $files,?callable $beforeApply=null): array
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!==$schema)throw new RuntimeException('Target schema mismatch.');
    $lock='accounting:migrate:'.substr(hash('sha256',$schema),0,40);
    $q=$db->prepare('SELECT GET_LOCK(?,0)');
    $q->execute([$lock]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Migration lock unavailable.');
    try{
        $rows=accountingMigrationRows($db);
        accountingMigrationValidate($files,$rows);
        if(!$rows){
            $count=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                AND LEFT(table_name,4)='acc_' AND table_name<>'acc_schema_migrations'")->fetchColumn();
            if((int)$count)throw new RuntimeException('Untracked accounting objects. Reconcile the schema first.');
        }
        $core=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('products','customers','orders','order_lines','receipts','shipments','shipment_lines',
                'fax_order_links','order_notifications','customer_order_number_sequences','inventory_availability')");
        $price=$db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name='products' AND column_name='unit_price'");
        if((int)$core->fetchColumn()!==11||(int)$price->fetchColumn()!==1)
            throw new RuntimeException('Core schema is incomplete. Check the core migration checklist first.');
        if(!array_diff_key($files,$rows)){
            accountingCheckSchema($db);
            return $rows;
        }
        if($beforeApply!==null)$beforeApply();
        $db->exec("CREATE TABLE IF NOT EXISTS acc_schema_migrations (
            migration_name VARCHAR(160) CHARACTER SET ascii PRIMARY KEY,
            checksum CHAR(64) CHARACTER SET ascii NOT NULL,
            state ENUM('started','applied') NOT NULL,
            started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            applied_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB");
        foreach($files as $name=>$file){
            if(isset($rows[$name]))continue;
            $db->prepare("INSERT INTO acc_schema_migrations(migration_name,checksum,state) VALUES (?,?,'started')")
                ->execute([$name,$file['sha']]);
            // The allowlisted files contain plain DDL only and terminate each statement on its own line.
            $sql=preg_replace('/^--[^\n]*$/m','',$file['sql']);
            foreach(explode(";\n",rtrim($sql)."\n") as $statement){
                if(trim($statement)!=='')$db->exec($statement);
            }
            if($name==='accounting/003-settlements.sql')accountingCheckSchema($db);
            $db->prepare("UPDATE acc_schema_migrations SET state='applied',applied_at=CURRENT_TIMESTAMP WHERE migration_name=?")
                ->execute([$name]);
        }
        accountingCheckSchema($db);
        return accountingMigrationRows($db);
    }finally{
        $q=$db->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$lock]);
    }
}
