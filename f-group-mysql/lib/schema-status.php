<?php
declare(strict_types=1);

// 資料庫狀態報告：每個 migration 有沒有跑、裡面建的表／欄位／索引現在在不在、哪些表不是 migration 建的。
// public/migrations-api.php（JSON API）和 cli/migrate.php check 都用這支。只讀，不會改資料庫。
require_once __DIR__.'/schema-migrations.php';

// 初始化 seed SQL（compose.yaml 的 docker-entrypoint-initdb.d）建立的基礎表，不屬於任何 migration
const SCHEMA_SEED_TABLES = ['customers', 'inventory_availability', 'line_audio_jobs', 'line_inbox', 'order_lines',
    'orders', 'phone_inbox', 'products', 'receipts', 'shipments'];

/** 從 SQL 找出這個檔案預期會建立／刪除的物件。 */
function schemaMigrationObjects(string $sql): array
{
    $sql = preg_replace('/^\s*--[^\n]*$/m', '', $sql);
    $id = '`?([A-Za-z0-9_]+)`?';
    $objects = [];
    $add = function (string $type, string $table, ?string $name, bool $present) use (&$objects) {
        $key = $type.':'.strtolower($table).($name !== null ? '.'.strtolower($name) : '');
        $objects[$key] = ['type' => $type, 'table' => $table, 'name' => $name, 'expect' => $present ? 'present' : 'absent'];
    };
    if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$id.'/i', $sql, $m)) foreach ($m[1] as $t) $add('table', $t, null, true);
    if (preg_match_all('/CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$id.'/i', $sql, $m))
        foreach ($m[1] as $t) $add('table', $t, null, true);
    if (preg_match_all('/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$id.'\s+ON\s+'.$id.'/i', $sql, $m, PREG_SET_ORDER))
        foreach ($m as $x) $add('index', $x[2], $x[1], true);
    if (preg_match_all('/DROP\s+(?:TABLE|VIEW)\s+(?:IF\s+EXISTS\s+)?'.$id.'/i', $sql, $m)) foreach ($m[1] as $t) $add('table', $t, null, false);
    // ALTER TABLE x ... 一直到分號或字串結束，逐一找 ADD/DROP COLUMN、ADD INDEX/KEY
    if (preg_match_all('/ALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?'.$id.'(.*?)(?:;|\'\s*\)|$)/is', $sql, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            [$table, $body] = [$x[1], $x[2]];
            if (preg_match_all('/ADD\s+COLUMN\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$id.'/i', $body, $c)) foreach ($c[1] as $col) $add('column', $table, $col, true);
            if (preg_match_all('/DROP\s+COLUMN\s+(?:IF\s+EXISTS\s+)?'.$id.'/i', $body, $c)) foreach ($c[1] as $col) $add('column', $table, $col, false);
            if (preg_match_all('/ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$id.'/i', $body, $c)) foreach ($c[1] as $ix) $add('index', $table, $ix, true);
            if (preg_match_all('/CHANGE\s+(?:COLUMN\s+)?(?:IF\s+EXISTS\s+)?'.$id.'\s+'.$id.'/i', $body, $c, PREG_SET_ORDER))
                foreach ($c as $ch) { if (strcasecmp($ch[1], $ch[2]) !== 0) $add('column', $table, $ch[1], false); $add('column', $table, $ch[2], true); }
            if (preg_match_all('/RENAME\s+COLUMN\s+'.$id.'\s+TO\s+'.$id.'/i', $body, $c, PREG_SET_ORDER))
                foreach ($c as $ch) { $add('column', $table, $ch[1], false); $add('column', $table, $ch[2], true); }
        }
    }
    return array_values($objects);
}

function schemaMigrationHasDataChanges(string $sql): bool
{
    $sql = preg_replace('/^\s*--[^\n]*$/m', '', $sql);
    return (bool)preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE)\b/im', $sql);
}

function schemaCurrentObjects(PDO $db): array
{
    $tables = [];
    foreach ($db->query('SELECT table_name AS t, table_type AS k, table_rows AS r FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $row)
        $tables[strtolower($row['t'])] = ['name' => $row['t'], 'view' => $row['k'] === 'VIEW', 'rows' => $row['r'] === null ? null : (int)$row['r']];
    $columns = [];
    foreach ($db->query('SELECT LOWER(CONCAT(table_name, \'.\', column_name)) FROM information_schema.columns WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $c) $columns[$c] = true;
    $indexes = [];
    foreach ($db->query('SELECT DISTINCT LOWER(CONCAT(table_name, \'.\', index_name)) FROM information_schema.statistics WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $c) $indexes[$c] = true;
    return [$tables, $columns, $indexes];
}

function schemaStatusReport(PDO $db, string $root): array
{
    $files = schemaMigrationFiles($root);
    $rows = schemaMigrationRows($db);
    [$tables, $columns, $indexes] = schemaCurrentObjects($db);
    $problems = schemaMigrationProblems($files, $rows);

    // 同一個物件後面的 migration 又刪掉／改掉時，前面那份不算「缺」
    $lastTouch = [];
    $parsed = [];
    foreach ($files as $name => $file) {
        $parsed[$name] = schemaMigrationObjects($file['sql']);
        foreach ($parsed[$name] as $o) $lastTouch[$o['type'].':'.strtolower($o['table']).'.'.strtolower((string)$o['name'])] = $name;
    }
    $migrationTables = [];
    $report = [];
    foreach ($files as $name => $file) {
        $row = $rows[$name] ?? null;
        $state = $row['state'] ?? 'pending';
        $checks = [];
        foreach ($parsed[$name] as $o) {
            $t = strtolower($o['table']);
            $key = $t.'.'.strtolower((string)$o['name']);
            $exists = match ($o['type']) {
                'table' => isset($tables[$t]),
                'column' => isset($columns[$key]),
                'index' => isset($indexes[$key]),
            };
            if ($o['type'] === 'table' && $o['expect'] === 'present') $migrationTables[$t] = $name;
            $later = $lastTouch[$o['type'].':'.$key] ?? $name;
            $ok = $exists === ($o['expect'] === 'present');
            $checks[] = $o + ['exists' => $exists, 'ok' => $ok || $later !== $name, 'superseded_by' => $later !== $name ? $later : null];
        }
        $missing = count(array_filter($checks, fn($c) => !$c['ok']));
        if (in_array($state, ['applied', 'baseline'], true)) {
            $health = isset($row) && !hash_equals($file['sha'], (string)$row['checksum']) ? 'changed' : ($missing ? 'drift' : 'ok');
        } else {
            $health = $state === 'started' ? 'failed' : 'pending';
        }
        $report[] = ['file' => $name, 'state' => $state, 'health' => $health, 'applied_at' => $row['applied_at'] ?? null,
            'data_changes' => schemaMigrationHasDataChanges($file['sql']), 'checks' => $checks, 'missing' => $missing];
    }
    foreach (array_diff_key($rows, $files) as $name => $row)
        $report[] = ['file' => $name, 'state' => $row['state'], 'health' => 'orphan', 'applied_at' => $row['applied_at'], 'data_changes' => false, 'checks' => [], 'missing' => 0];

    $other = [];
    foreach ($tables as $t => $info) {
        if (isset($migrationTables[$t])) continue;
        $source = in_array($t, SCHEMA_SEED_TABLES, true) ? 'seed' : (in_array($t, [SCHEMA_MIGRATION_TABLE, 'acc_schema_migrations'], true) ? 'ledger'
            : (str_starts_with($t, 'acc_') ? 'accounting' : 'untracked'));
        $other[] = ['table' => $info['name'], 'source' => $source, 'rows' => $info['rows'], 'view' => $info['view']];
    }
    usort($other, fn($a, $b) => [$a['source'], $a['table']] <=> [$b['source'], $b['table']]);

    $accounting = [];
    $accRows = [];
    if (isset($tables['acc_schema_migrations']))
        $accRows = array_column($db->query('SELECT migration_name, state, applied_at FROM acc_schema_migrations')->fetchAll(PDO::FETCH_ASSOC), null, 'migration_name');
    foreach (glob($root.'/migrations/accounting/*.sql') ?: [] as $path) {
        $n = 'accounting/'.basename($path);
        $accounting[] = ['file' => $n, 'state' => $accRows[$n]['state'] ?? 'pending', 'applied_at' => $accRows[$n]['applied_at'] ?? null];
    }

    $backups = [];
    if (($dir = getenv('OO_FARM_MIGRATION_BACKUP_DIR')) && is_dir($dir)) {
        $list = glob(rtrim($dir, '/').'/*-pre-migrate.sql.gz') ?: [];
        rsort($list, SORT_STRING);
        foreach (array_slice($list, 0, 5) as $f) $backups[] = ['file' => basename($f), 'bytes' => filesize($f), 'at' => gmdate('c', (int)filemtime($f))];
    }
    $counts = array_count_values(array_column($report, 'health'));
    return [
        'schema' => (string)$db->query('SELECT DATABASE()')->fetchColumn(),
        'generated_at' => gmdate('c'),
        'summary' => ['ok' => $counts['ok'] ?? 0, 'pending' => $counts['pending'] ?? 0, 'failed' => $counts['failed'] ?? 0,
            'drift' => $counts['drift'] ?? 0, 'changed' => $counts['changed'] ?? 0, 'orphan' => $counts['orphan'] ?? 0,
            'untracked_tables' => count(array_filter($other, fn($o) => $o['source'] === 'untracked'))],
        'healthy' => !$problems && empty($counts['pending']) && empty($counts['drift']) && empty($counts['failed']),
        'problems' => $problems,
        'migrations' => $report,
        'other_tables' => $other,
        'accounting' => $accounting,
        'backups' => $backups,
    ];
}
