<?php
declare(strict_types=1);

// php /tools/migrate.php status|check|apply|baseline NNN|retry NNN-名稱.sql|resolve NNN-名稱.sql
// 說明見 docs/db-migrations.md。正式站由 Coolify 每次部署完自動執行 apply。

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
if (!is_file($root.'/public/workbench-bootstrap.php')) $root = '/srv/workbench';
require_once $root.'/public/workbench-bootstrap.php';
require_once $root.'/lib/schema-migrations.php';
require_once $root.'/lib/schema-status.php';

$mode = $argv[1] ?? '';
$arg = $argv[2] ?? '';
$usage = "Usage: php migrate.php status | check | apply | baseline <NNN> | retry <NNN-name.sql> | resolve <NNN-name.sql>\n";
if (!in_array($mode, ['status', 'check', 'apply', 'baseline', 'retry', 'resolve'], true)
    || ($mode === 'baseline' && !preg_match('/^\d{3}$/D', $arg))
    || (in_array($mode, ['retry', 'resolve'], true) && $arg === '')) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    $db = connectFarmDatabase();
    $files = schemaMigrationFiles($root);
    $schema = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    if ($mode === 'check') {
        // 跟 migrations-api.php 一樣的報告；有問題時 exit 1
        $report = schemaStatusReport($db, $root);
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT).PHP_EOL;
        exit($report['healthy'] ? 0 : 1);
    }
    if ($mode === 'apply') {
        $done = schemaMigrate($db, $files, fn($m) => print($m.PHP_EOL));
        echo $schema.': '.($done ? count($done).' migration(s) applied' : 'up to date').PHP_EOL;
        if (getenv('OO_FARM_ACCOUNTING_AUTO_UPGRADE') === '1') {
            require_once $root.'/lib/accounting-post-deploy.php';
            try {
                accountingPostDeploy($db, $root, $schema, __DIR__.'/init-accounting-prices.php', fn($m) => print($m.PHP_EOL));
            } catch (PDOException $e) {
                throw new RuntimeException('Accounting migration failed (SQLSTATE '.$e->getCode().'). Check the accounting ledger.');
            }
        }
    } elseif ($mode === 'baseline') {
        foreach (schemaMigrationBaseline($db, $files, $arg) as $n) echo 'baseline '.$n.PHP_EOL;
    } elseif ($mode === 'retry') {
        schemaMigrationRetry($db, $arg);
        echo 'will re-run '.$arg.' on next apply'.PHP_EOL;
    } elseif ($mode === 'resolve') {
        schemaMigrationResolve($db, $files, $arg);
        echo 'resolved '.$arg.PHP_EOL;
    }
    $rows = schemaMigrationRows($db);
    if ($mode === 'status') {
        echo $schema.PHP_EOL;
        foreach ($files as $name => $file) echo str_pad($rows[$name]['state'] ?? 'pending', 9).' '.$name.PHP_EOL;
    }
    if ($problems = schemaMigrationProblems($files, $rows)) {
        fwrite(STDERR, implode(PHP_EOL, $problems).PHP_EOL);
        exit(1);
    }
} catch (PDOException $e) {
    fwrite(STDERR, 'Migration SQL failed (SQLSTATE '.$e->getCode().'): '.$e->getMessage().PHP_EOL
        .'Run "status", fix the schema by hand, then "retry <file>" or "resolve <file>". Do not edit an applied file.'.PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
