<?php
declare(strict_types=1);
require_once __DIR__ . '/workbench-bootstrap.php';

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$secret = getenv('OO_FARM_LINE_CHANNEL_SECRET');
if (!$secret) {
    http_response_code(503);
    exit;
}
$raw = file_get_contents('php://input', false, null, 0, 1048577);
if ($raw === false || strlen($raw) > 1048576) {
    http_response_code(413);
    exit;
}
$signature = base64_encode(hash_hmac('sha256', $raw, $secret, true));
if (!hash_equals($signature, $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '')) {
    http_response_code(401);
    exit;
}

try {
    $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($payload['events'] ?? null) || !array_is_list($payload['events'])) {
        throw new JsonException('Expected LINE events');
    }
} catch (JsonException $e) {
    http_response_code(400);
    exit;
}

$messages = [];
$taipei = new DateTimeZone('Asia/Taipei');
foreach ($payload['events'] as $event) {
    if (($event['source']['type'] ?? null) !== 'user') continue;
    $timestamp = $event['timestamp'] ?? null;
    if (!is_int($timestamp) || $timestamp < 0 || $timestamp > 253402214399000) continue;
    $receivedAt = (new DateTimeImmutable('@' . intdiv($timestamp, 1000)))
        ->setTimezone($taipei)->format('Y-m-d H:i:s');
    $type = $event['type'] ?? '';
    if ($type === 'message' && ($event['message']['type'] ?? null) === 'text') {
        $id = $event['message']['id'] ?? null;
        $text = $event['message']['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || strlen($text) > 65535) continue;
        $userId = $event['source']['userId'] ?? null;
        $sender = is_string($userId) ? substr(hash('sha256', $userId), 0, 12) : null;
        $unsentAt = null;
    } elseif ($type === 'unsend') {
        $id = $event['unsend']['messageId'] ?? null;
        $text = $sender = null;
        $unsentAt = $receivedAt;
    } else {
        continue;
    }
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) continue;
    $source = 'SRC-LINE-' . substr(hash('sha256', $id), 0, 26);
    $messages[] = [$id, $source, $sender, $text, $receivedAt, $unsentAt];
}

try {
    if ($messages) {
        $db = connectFarmDatabase();
        $insert = $db->prepare("INSERT INTO line_inbox
            (message_id, source_id, sender_code, raw_text, received_at, unsent_at) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE raw_text = IF(VALUES(unsent_at) IS NOT NULL, NULL, raw_text),
                sender_code = IF(VALUES(unsent_at) IS NOT NULL, NULL, sender_code),
                unsent_at = COALESCE(unsent_at, VALUES(unsent_at))");
        $db->beginTransaction();
        foreach ($messages as $message) $insert->execute($message);
        $db->commit();
    }
    echo '{"ok":true}';
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('LINE inbox storage failed: ' . $e->getCode());
    http_response_code(503);
}
