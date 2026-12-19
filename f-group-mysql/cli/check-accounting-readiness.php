<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
if (!is_file($root . '/public/workbench-bootstrap.php')) $root = '/srv/workbench';
require_once $root . '/public/workbench-bootstrap.php';
require_once $root . '/lib/accounting.php';

try {
    foreach (['pdo_mysql','mbstring','curl','fileinfo','openssl'] as $extension) {
        if (!extension_loaded($extension)) throw new RuntimeException('Missing extension: ' . $extension);
    }
    $db = connectFarmDatabase();
    $db->query('SELECT 1 FROM inventory_availability LIMIT 1')->fetchColumn();
    $enabled = accountingEnabled($db);
    if ($enabled) {
        $db->query('SELECT document_id FROM acc_balances LIMIT 1')->fetchColumn();
        $db->query('SELECT payment_id FROM acc_cash_events LIMIT 1')->fetchColumn();
    }
    echo $enabled ? "READY accounting core-011/accounting-003\n" : "READY workbench (accounting disabled)\n";
} catch (Throwable $error) {
    if ($error instanceof PDOException) {
        fwrite(STDERR, "NOT READY: database connection or permissions failed.\n");
    } else {
        fwrite(STDERR, "NOT READY: " . $error->getMessage() . "\n");
    }
    exit(1);
}
