<?php
declare(strict_types=1);
require_once __DIR__ . '/workbench-bootstrap.php';

header('Cache-Control: no-store');
header('Cross-Origin-Resource-Policy: same-origin');
header('X-Content-Type-Options: nosniff');

if (!isLocalWorkbenchRequest()) {
    http_response_code(403);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

$folder = getenv('OO_FARM_RECEIPT_LABELS') ?: __DIR__ . '/attachments';
$entries = @scandir($folder);
if ($entries === false) {
    http_response_code(503);
    exit;
}

$images = [];
foreach ($entries as $name) {
    if (!preg_match('/\.(png|jpe?g)$/iD', $name)) continue;
    $path = $folder . '/' . $name;
    if (!is_link($path) && is_file($path) && ($size = @filesize($path)) !== false && $size <= 2097152) {
        $images[$name] = $path;
    }
}

if (!isset($_GET['file'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_keys($images), JSON_THROW_ON_ERROR);
    exit;
}

$name = $_GET['file'];
$path = is_string($name) ? ($images[$name] ?? null) : null;
if (!$path) {
    http_response_code(404);
    exit;
}
$info = @getimagesize($path);
$mime = $info['mime'] ?? '';
if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
    http_response_code(415);
    exit;
}
header('Content-Type: ' . $mime);
readfile($path);
