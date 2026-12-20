<?php
declare(strict_types=1);

// 通用 schema migration：f-group-mysql/migrations/NNN-名稱.sql 依檔名順序套用，記在 schema_migrations。
// 用法與規則見 docs/db-migrations.md。會計模組 migrations/accounting/ 另有自己的流程（migrate-accounting.php），這裡不處理。

const SCHEMA_MIGRATION_TABLE = 'schema_migrations';

function schemaMigrationFiles(string $root): array
{
    $files = [];
    $paths = glob($root.'/migrations/[0-9][0-9][0-9]-*.sql') ?: [];
    sort($paths, SORT_STRING);
    foreach ($paths as $path) {
        $name = basename($path);
        $sql = file_get_contents($path);
        if (!is_string($sql) || trim($sql) === '') throw new RuntimeException('Empty migration '.$name);
        $sql = str_replace("\r\n", "\n", $sql);
        $files[$name] = ['sha' => hash('sha256', $sql), 'sql' => $sql];
    }
    $numbers = array_map(fn($n) => substr($n, 0, 3), array_keys($files));
    $dupes = array_unique(array_diff_assoc($numbers, array_unique($numbers)));
    if ($dupes) throw new RuntimeException('Duplicate migration number: '.implode(', ', $dupes).'. Renumber the newer file.');
    return $files;
}

function schemaMigrationRows(PDO $db): array
{
    $q = $db->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = '".SCHEMA_MIGRATION_TABLE."'");
    if (!(int)$q->fetchColumn()) return [];
    $rows = $db->query('SELECT migration_name, checksum, state, applied_at FROM '.SCHEMA_MIGRATION_TABLE)->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows, null, 'migration_name');
}

/** 回傳問題清單（空陣列表示可以安全套用）。 */
function schemaMigrationProblems(array $files, array $rows): array
{
    $problems = [];
    foreach ($rows as $name => $row) {
        if (!isset($files[$name])) {
            $problems[] = $name.': recorded in '.SCHEMA_MIGRATION_TABLE.' but the file is gone. Do not delete or rename applied migrations.';
            continue;
        }
        if ($row['state'] === 'started') {
            $problems[] = $name.': a previous run failed half-way. Inspect the schema, finish or undo it by hand, then run "retry '.$name.'" (re-run the file on next apply) or "resolve '.$name.'" (mark it done).';
            continue;
        }
        if (!hash_equals($files[$name]['sha'], (string)$row['checksum'])) {
            $problems[] = $name.': file changed after it was applied. Revert the edit and put the change in a new migration file.';
        }
    }
    return $problems;
}

function schemaMigrationEnsureLedger(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS '.SCHEMA_MIGRATION_TABLE." (
        migration_name VARCHAR(160) CHARACTER SET ascii PRIMARY KEY,
        checksum CHAR(64) CHARACTER SET ascii NOT NULL,
        state ENUM('started','applied','baseline') NOT NULL,
        started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        applied_at TIMESTAMP NULL DEFAULT NULL
    ) ENGINE=InnoDB");
}

function schemaMigrationWithLock(PDO $db, callable $fn)
{
    $lock = 'oo-farm:migrate:'.substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $q = $db->prepare('SELECT GET_LOCK(?, 30)');
    $q->execute([$lock]);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Another migration run holds the lock.');
    try {
        return $fn();
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

function schemaMigrationStatements(string $sql): array
{
    // 每個敘述以「行尾分號」結束；整行 -- 註解先拿掉。不支援 DELIMITER／預存程序本體。
    $sql = preg_replace('/^\s*--[^\n]*$/m', '', $sql);
    $out = [];
    foreach (preg_split('/;[ \t]*\n/', rtrim($sql)."\n") as $statement) {
        $statement = trim($statement);
        if ($statement !== '' && $statement !== ';') $out[] = rtrim($statement, ';');
    }
    return $out;
}

/** 套用前備份整個資料庫（有設定 OO_FARM_MIGRATION_BACKUP_DIR 才做；設定了卻失敗就中止）。 */
function schemaMigrationBackup(string $tag = ''): ?string
{
    $dir = getenv('OO_FARM_MIGRATION_BACKUP_DIR');
    if (!$dir) return null;
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('Cannot create backup dir '.$dir);
    $dsn = (string)getenv('OO_FARM_DB_DSN');
    if (!preg_match('/host=([^;]+)/', $dsn, $h) || !preg_match('/dbname=([^;]+)/', $dsn, $d))
        throw new RuntimeException('Backup needs host and dbname in OO_FARM_DB_DSN.');
    $file = rtrim($dir, '/').'/'.$d[1].'-'.gmdate('Ymd-His').$tag.'-pre-migrate.sql';
    $port = preg_match('/(?:^|;)port=(\d+)(?:;|$)/D', $dsn, $match) ? ' -P '.escapeshellarg($match[1]) : '';
    $cmd = 'mariadb-dump --single-transaction --routines --triggers -h '.escapeshellarg($h[1])
        .$port.' -u '.escapeshellarg((string)getenv('OO_FARM_DB_USER')).' --result-file='.escapeshellarg($file).' '.escapeshellarg($d[1])
        .' && gzip -f '.escapeshellarg($file);
    $env = ['MYSQL_PWD' => (string)getenv('OO_FARM_DB_PASSWORD'), 'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];
    $p = proc_open(['sh', '-c', $cmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($p)) throw new RuntimeException('Cannot start mariadb-dump.');
    $err = stream_get_contents($pipes[2]);
    stream_get_contents($pipes[1]);
    if (proc_close($p) !== 0 || !is_file($file.'.gz')) throw new RuntimeException('Backup failed, nothing applied: '.trim((string)$err));
    $old = glob(rtrim($dir, '/').'/*-pre-migrate.sql.gz') ?: [];
    rsort($old, SORT_STRING);
    foreach (array_slice($old, 20) as $stale) @unlink($stale);
    return $file.'.gz';
}

/** 套用所有還沒跑過的 migration，回傳這次套用的檔名。 */
function schemaMigrate(PDO $db, array $files, ?callable $log = null): array
{
    $log ??= function (string $m): void {};
    return schemaMigrationWithLock($db, function () use ($db, $files, $log) {
        $rows = schemaMigrationRows($db);
        if ($problems = schemaMigrationProblems($files, $rows)) throw new RuntimeException(implode("\n", $problems));
        $pending = array_diff_key($files, $rows);
        if (!$pending) return [];
        if ($backup = schemaMigrationBackup()) $log('backup '.$backup);
        schemaMigrationEnsureLedger($db);
        $done = [];
        foreach ($pending as $name => $file) {
            $db->prepare('INSERT INTO '.SCHEMA_MIGRATION_TABLE."(migration_name, checksum, state) VALUES (?, ?, 'started')")
                ->execute([$name, $file['sha']]);
            foreach (schemaMigrationStatements($file['sql']) as $statement) {
                // 用 query 而不是 exec：EXECUTE 之類的敘述可能回傳結果集，要讀完才能跑下一句
                $st = $db->query($statement);
                if ($st->columnCount() > 0) $st->fetchAll();
                $st->closeCursor();
            }
            $db->prepare('UPDATE '.SCHEMA_MIGRATION_TABLE." SET state = 'applied', applied_at = CURRENT_TIMESTAMP WHERE migration_name = ?")
                ->execute([$name]);
            $log('applied '.$name);
            $done[] = $name;
        }
        return $done;
    });
}

/** 把「已經手動套用過」的檔案登記成 baseline，不執行 SQL。$through 是最後一個檔號（例如 015）。 */
function schemaMigrationBaseline(PDO $db, array $files, string $through): array
{
    return schemaMigrationWithLock($db, function () use ($db, $files, $through) {
        schemaMigrationEnsureLedger($db);
        $rows = schemaMigrationRows($db);
        $marked = [];
        foreach ($files as $name => $file) {
            if (strcmp(substr($name, 0, 3), $through) > 0) break;
            if (isset($rows[$name])) continue;
            $db->prepare('INSERT INTO '.SCHEMA_MIGRATION_TABLE."(migration_name, checksum, state, applied_at) VALUES (?, ?, 'baseline', CURRENT_TIMESTAMP)")
                ->execute([$name, $file['sha']]);
            $marked[] = $name;
        }
        return $marked;
    });
}

/** 失敗的 migration 改好檔案、清掉做到一半的變更後，刪掉 started 紀錄，下次 apply 會重跑。 */
function schemaMigrationRetry(PDO $db, string $name): void
{
    $q = $db->prepare('DELETE FROM '.SCHEMA_MIGRATION_TABLE." WHERE migration_name = ? AND state = 'started'");
    $q->execute([$name]);
    if ($q->rowCount() !== 1) throw new RuntimeException($name.' is not in the started state.');
}

/** 修好跑到一半失敗的 migration 後，把它標成已套用。 */
function schemaMigrationResolve(PDO $db, array $files, string $name): void
{
    if (!isset($files[$name])) throw new RuntimeException('No such migration file '.$name);
    $q = $db->prepare('UPDATE '.SCHEMA_MIGRATION_TABLE." SET state = 'applied', checksum = ?, applied_at = CURRENT_TIMESTAMP
        WHERE migration_name = ? AND state = 'started'");
    $q->execute([$files[$name]['sha'], $name]);
    if ($q->rowCount() !== 1) throw new RuntimeException($name.' is not in the started state.');
}
