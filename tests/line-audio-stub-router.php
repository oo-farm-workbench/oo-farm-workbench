<?php
declare(strict_types=1);
// 測試用假服務（不連真的 LINE、不跑 Whisper 模型）：
//   GET  /v2/bot/message/{id}/content  模擬 LINE 內容 API，回傳 datasets/voice-demo 的合成錄音
//   POST /inference                    模擬 whisper-server，回傳固定逐字稿
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$calls = '/tmp/line-audio-stub-calls.log';

if (preg_match('#^/v2/bot/message/([A-Za-z0-9_-]+)/content$#', $path, $m)) {
    file_put_contents($calls, "content $m[1]\n", FILE_APPEND);
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access-token') { http_response_code(401); exit; }
    if ($m[1] === 'expired') { http_response_code(404); echo '{"message":"Not found"}'; exit; }
    if ($m[1] === 'preparing') { http_response_code(202); exit; }
    header('Content-Type: audio/x-m4a');
    readfile('/datasets/voice-demo/phone-order-test.wav');
    exit;
}
if ($path === '/inference' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK && $_FILES['file']['size'] > 0;
    file_put_contents($calls, 'inference ' . ($ok ? $_FILES['file']['size'] : 'missing') . "\n", FILE_APPEND);
    if (!$ok) { http_response_code(400); exit; }
    header('Content-Type: application/json');
    echo json_encode(['text' => '客戶代碼 C21，明天請送菠菜，六公斤裝，兩箱。'], JSON_UNESCAPED_UNICODE);
    exit;
}
http_response_code(404);
