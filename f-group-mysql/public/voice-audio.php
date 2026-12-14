<?php
declare(strict_types=1);
// 工作台播放電話錄音／LINE 語音原檔：從 MinIO 讀出來直接回給瀏覽器。只有工作台網址能用。
require_once __DIR__ . '/workbench-bootstrap.php';
require_once dirname(__DIR__) . '/lib/object-storage.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');

function voiceAudioFail(int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if (!isLocalWorkbenchRequest() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') voiceAudioFail(403, '只能從工作台開啟。');
$sourceId = $_GET['source_id'] ?? '';
if (!is_string($sourceId) || !preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $sourceId)) voiceAudioFail(404, '找不到錄音。');
try {
    $lookup = connectFarmDatabase()->prepare('SELECT audio_key FROM phone_inbox WHERE source_id = ?');
    $lookup->execute([$sourceId]);
    $key = $lookup->fetchColumn();
    if (!is_string($key) || $key === '') voiceAudioFail(404, '這筆草稿沒有保存原始錄音。');
    $object = objectGet($key, 8388608);
    if ($object === null) voiceAudioFail(404, '原始錄音已經不在了。');
} catch (Throwable $e) {
    error_log('voice audio read failed: ' . get_class($e));
    voiceAudioFail(503, '錄音暫時讀不到，請稍後再試。');
}
$type = preg_match('#^(audio|video)/[A-Za-z0-9.+-]+$#D', $object['type']) ? $object['type'] : 'application/octet-stream';
header('Content-Type: ' . $type);
header("Content-Security-Policy: sandbox; default-src 'none'");
header('Content-Length: ' . strlen($object['bytes']));
echo $object['bytes'];
