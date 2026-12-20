<?php
declare(strict_types=1);
// 測試用假服務（不連真的 LINE、不跑 Whisper 模型）：
//   GET  /v2/bot/message/{id}/content  模擬 LINE 內容 API，回傳 datasets/voice-demo 的合成錄音
//   POST /inference                    模擬 whisper-server，回傳固定逐字稿
//   POST /v2/bot/message/reply         模擬 LINE reply API，記在 /tmp/line-reply-calls.log；replyToken=reply-fail 回 400
//   POST /v2/bot/message/broadcast     模擬 LINE broadcast API，記在 /tmp/line-broadcast-calls.log（含 X-Line-Retry-Key）；
//                                      /tmp/line-broadcast-mode 內容 quota／rate／forbidden／server／accepted 模擬 429／429／403／500／409
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$calls = '/tmp/line-audio-stub-calls.log';

if (preg_match('#^/v2/bot/message/([A-Za-z0-9_-]+)/content$#', $path, $m)) {
    file_put_contents($calls, "content $m[1]\n", FILE_APPEND);
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access-token') { http_response_code(401); exit; }
    if ($m[1] === 'expired') { http_response_code(404); echo '{"message":"Not found"}'; exit; }
    if (str_starts_with($m[1], 'preparing')) { http_response_code(202); exit; }
    // LINE 圖片／檔案（傳真原件）：img* 回 PNG、pdf* 回 PDF、bad* 回不支援的格式
    if (str_starts_with($m[1], 'img')) { header('Content-Type: image/png'); readfile('/tests/fixtures/fax/missing-unit.png'); exit; }
    if (str_starts_with($m[1], 'pdf')) { header('Content-Type: application/pdf'); readfile('/tests/fixtures/fax/禾日小館_2026-12-10.pdf'); exit; }
    if (str_starts_with($m[1], 'bad')) { header('Content-Type: application/zip'); echo "PK\x03\x04 not a fax"; exit; }
    header('Content-Type: audio/x-m4a');
    readfile('/datasets/voice-demo/phone-order-test.wav');
    exit;
}
if ($path === '/v2/bot/message/push') {
    $body=json_decode(file_get_contents('php://input'),true);
    $mode=is_file('/tmp/order-push-mode') ? trim(file_get_contents('/tmp/order-push-mode')) : '';
    file_put_contents('/tmp/order-push.log',json_encode(['key'=>$_SERVER['HTTP_X_LINE_RETRY_KEY'] ?? '', 'body'=>$body])."\n",FILE_APPEND);
    if ($mode==='fail') { http_response_code(500); echo '{}'; exit; }
    if ($mode==='accepted') { http_response_code(409); header('X-Line-Accepted-Request-Id: previous'); }
    echo '{}'; exit;
}
if ($path === '/v2/bot/message/reply' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access-token') { http_response_code(401); exit; }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $token = $body['replyToken'] ?? null;
    file_put_contents('/tmp/line-reply-calls.log', json_encode(['token' => $token,
        'text' => $body['messages'][0]['text'] ?? null, 'messages' => $body['messages'] ?? []], JSON_UNESCAPED_UNICODE) . "
", FILE_APPEND);
    header('Content-Type: application/json');
    if ($token === 'reply-fail') { http_response_code(400); echo '{"message":"Invalid reply token"}'; exit; }
    echo '{}';
    exit;
}
if ($path === '/v2/bot/message/broadcast' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access-token') { http_response_code(401); exit; }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $retryKey = $_SERVER['HTTP_X_LINE_RETRY_KEY'] ?? null;
    $mode = is_file('/tmp/line-broadcast-mode') ? trim((string)file_get_contents('/tmp/line-broadcast-mode')) : '';
    file_put_contents('/tmp/line-broadcast-calls.log', json_encode(['retry_key' => $retryKey, 'mode' => $mode,
        'type' => $body['messages'][0]['type'] ?? null, 'text' => $body['messages'][0]['text'] ?? null], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    header('Content-Type: application/json');
    header('X-Line-Request-Id: req-' . substr(hash('sha256', (string)$retryKey), 0, 12));
    [$code, $reply] = match ($mode) {
        'quota' => [429, '{"message":"You have reached your monthly limit."}'],
        'rate' => [429, '{"message":"Too Many Requests"}'],
        'forbidden' => [403, '{"message":"Access to this API is not available for your account"}'],
        'server' => [500, '{"message":"Internal server error"}'],
        'accepted' => [409, '{"message":"The retry key is already accepted"}'],
        default => [200, '{}'],
    };
    if ($code === 409) header('X-Line-Accepted-Request-Id: req-accepted');
    http_response_code($code);
    echo $reply;
    exit;
}
// 模擬 LINE Get profile：U 開頭 32 碼 hex 回「測試好友-<前 4 碼>」；Uffff… 回 404
if (preg_match('#^/v2/bot/profile/(U[0-9a-f]{32})$#', $path, $m)) {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access-token') { http_response_code(401); exit; }
    file_put_contents('/tmp/line-profile-calls.log', $m[1] . "\n", FILE_APPEND);
    header('Content-Type: application/json');
    if (str_starts_with($m[1], 'Uffff')) { http_response_code(404); echo '{"message":"Not found"}'; exit; }
    echo json_encode(['userId' => $m[1], 'displayName' => '測試好友-' . substr($m[1], 1, 4)], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($path === '/inference' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK && $_FILES['file']['size'] > 0;
    file_put_contents($calls, 'inference ' . ($ok ? $_FILES['file']['size'] : 'missing') . "\n", FILE_APPEND);
    if (!$ok) { http_response_code(400); exit; }
    header('Content-Type: application/json');
    // /tmp/whisper-text 存在時回它的內容（tests/voice-order-notify.php 測非訂購語音用）
    $heard = is_file('/tmp/whisper-text') ? trim((string)file_get_contents('/tmp/whisper-text')) : '客戶代碼 C21，明天請送菠菜，六公斤裝，兩箱。';
    echo json_encode(['text' => $heard], JSON_UNESCAPED_UNICODE);
    exit;
}
http_response_code(404);
