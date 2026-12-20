<?php
declare(strict_types=1);
// GET migrations-api.php：資料庫 migration 狀態（JSON，只讀）。
// 每個 migration 有沒有跑、裡面建的表／欄位／索引現在在不在、哪些表沒有 migration、最近的自動備份。
// healthy=false 時 HTTP 狀態碼還是 200，看 healthy 和 problems。說明見 docs/db-migrations.md。
// 不提供從網頁執行 migration：套用只在部署時由 Coolify 跑 php /tools/migrate.php apply。
require_once __DIR__.'/workbench-bootstrap.php';
require_once dirname(__DIR__).'/lib/schema-status.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');

function migrationsApiFail(int $status, string $error): never {
    http_response_code($status);
    echo json_encode(['error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') migrationsApiFail(405, '只接受 GET。');
if (!isLocalWorkbenchRequest()) migrationsApiFail(403, '只能從工作台網址開啟。');
try {
    $report = schemaStatusReport(connectFarmDatabase(), dirname(__DIR__));
} catch (Throwable $e) {
    error_log('migrations-api failed: '.$e->getMessage());
    migrationsApiFail(503, '資料庫狀態暫時讀不到。');
}
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
