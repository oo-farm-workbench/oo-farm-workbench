<?php
declare(strict_types=1);

require_once __DIR__.'/accounting.php';
require_once __DIR__.'/accounting-migrations.php';

function accountingPostDeploy(PDO $db, string $root, string $schema, string $priceScript, callable $log): void
{
    if (getenv('OO_FARM_DEMO_MODE') !== '1'
        || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $schema)
        || getenv('OO_FARM_ACCOUNTING_SCHEMA') !== $schema) {
        throw new RuntimeException('Accounting auto-upgrade requires demo mode and an explicit matching schema.');
    }

    $files = accountingMigrationFiles($root);
    schemaMigrationWithLock($db, static function () use ($db, $schema, $files, $log): void {
        accountingMigrate($db, $schema, $files, static function () use ($log): void {
            if (getenv('OO_FARM_ACCOUNTING_ENABLED') !== '0') {
                throw new RuntimeException('Set OO_FARM_ACCOUNTING_ENABLED=0 before an accounting upgrade.');
            }
            try {
                $backup = schemaMigrationBackup('-accounting-'.bin2hex(random_bytes(4)));
            } catch (RuntimeException) {
                throw new RuntimeException('Accounting upgrade stopped because the pre-migration backup failed.');
            }
            if ($backup === null) {
                throw new RuntimeException('Set OO_FARM_MIGRATION_BACKUP_DIR before an accounting upgrade.');
            }
            $log('accounting backup '.basename($backup));
        });
        $log('accounting schema ready');
    });

    // Reuse the price tool in read-only mode. Its full JSON is for an operator, not the deploy log.
    $preview = proc_open([PHP_BINARY, $priceScript, 'dry-run', $schema],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($preview)) {
        throw new RuntimeException('Could not start the price preview. Keep accounting disabled.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($preview);
    $plan = is_string($output) ? json_decode($output, true) : null;
    if ($status !== 0 || !is_array($plan) || ($plan['mode'] ?? '') !== 'dry-run') {
        throw new RuntimeException('Price preview failed. Run the price tool manually and keep accounting disabled.');
    }
    $log(sprintf('accounting price preview: %d eligible, %d existing, %d to review; no prices written',
        count($plan['planned']), count($plan['existing']), count($plan['review'])));
}
