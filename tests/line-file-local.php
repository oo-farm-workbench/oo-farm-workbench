<?php
declare(strict_types=1);
// 在 web 容器內執行（接在 line-audio-local.php 之後）：LINE 圖片／檔案 → 傳真文件。
// 送出已簽章的模擬 webhook，跑 worker，檢查 fax_documents、MinIO 與工作台 API。
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/object-storage.php';

function expectFile(bool $condition, string $label): void {
    if (!$condition) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
    echo "PASS $label\n";
}

function postFileEvents(array $events): int {
    $body = json_encode(['destination' => 'Uxxxxxxxx', 'events' => $events], JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, getenv('OO_FARM_LINE_CHANNEL_SECRET'), true));
    $curl = curl_init(getenv('WEBHOOK_URL'));
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Line-Signature: ' . $signature]]);
    curl_exec($curl);
    return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

function fileEvent(string $id, string $type, array $extra = []): array {
    return ['type' => 'message', 'mode' => 'active', 'timestamp' => 1796601600000, // 2026-12-07 08:00 Taipei
        'webhookEventId' => 'EV' . $id, 'deliveryContext' => ['isRedelivery' => false],
        'source' => ['type' => 'user', 'userId' => 'U0123456789abcdef0123456789abcdef'],
        'replyToken' => 'dummy', 'message' => ['id' => $id, 'type' => $type] + $extra];
}

function fileJob(PDO $db, string $id): array|false {
    $q = $db->prepare('SELECT * FROM line_file_jobs WHERE message_id = ?');
    $q->execute([$id]);
    return $q->fetch();
}

function workbenchGet(string $path): array {
    $curl = curl_init(str_replace('line-webhook.php', $path, getenv('WEBHOOK_URL')));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8787']]);
    $body = (string)curl_exec($curl);
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
}

$db = connectFarmDatabase();
$line = ['contentProvider' => ['type' => 'line']];
expectFile(postFileEvents([
    fileEvent('img000000001', 'image', $line),
    fileEvent('pdf000000001', 'file', ['fileName' => '和日訂單.pdf', 'fileSize' => 160556]),
    fileEvent('bad000000001', 'file', ['fileName' => 'order.pdf', 'fileSize' => 20]),
    fileEvent('img000000002', 'image', ['contentProvider' => ['type' => 'external', 'originalContentUrl' => 'https://example.com/a.jpg']]),
    fileEvent('xls000000001', 'file', ['fileName' => 'order.xlsx', 'fileSize' => 2000]),
    fileEvent('pdf000000002', 'file', ['fileName' => 'huge.pdf', 'fileSize' => 9000000]),
    fileEvent('img000000003', 'image', $line),
    fileEvent('preparing-img', 'image', $line),
]) === 200, '圖片／檔案事件回 200');
expectFile((int)$db->query('SELECT COUNT(*) FROM line_file_jobs')->fetchColumn() === 5,
    '只排入 LINE 圖片與 PDF／JPG／PNG 檔案（外部圖片、xlsx、超過 8 MB 略過）');
expectFile(postFileEvents([fileEvent('img000000001', 'image', $line)]) === 200
    && (int)$db->query('SELECT COUNT(*) FROM line_file_jobs')->fetchColumn() === 5, '重送不會重複排程');

// 還沒下載就被客戶收回
expectFile(postFileEvents([['type' => 'unsend', 'mode' => 'active', 'timestamp' => 1796601700000,
    'webhookEventId' => 'EVunsendimg', 'deliveryContext' => ['isRedelivery' => false],
    'source' => ['type' => 'user', 'userId' => 'U0123456789abcdef0123456789abcdef'],
    'unsend' => ['messageId' => 'img000000003']]]) === 200, '收回事件回 200');

echo (string)shell_exec('php /tools/process-line-audio.php 2>&1');

$img = fileJob($db, 'img000000001');
$pdf = fileJob($db, 'pdf000000001');
expectFile($img['status'] === 'done' && strlen((string)$img['fax_id']) === 24, 'LINE 圖片保存成傳真文件');
expectFile($pdf['status'] === 'done' && strlen((string)$pdf['fax_id']) === 24, 'LINE PDF 保存成傳真文件');
$doc = $db->prepare('SELECT * FROM fax_documents WHERE fax_id = ?');
$doc->execute([$pdf['fax_id']]);
$pdfDoc = $doc->fetch();
expectFile($pdfDoc['original_name'] === 'LINE · 和日訂單.pdf' && $pdfDoc['mime_type'] === 'application/pdf',
    '清單名稱標示 LINE 與原檔名');
expectFile($pdfDoc['received_at'] === '2026-12-07 00:00:00', '收到時間換成 UTC 存（台北 08:00）');
$doc->execute([$img['fax_id']]);
$imgDoc = $doc->fetch();
expectFile($imgDoc['original_name'] === 'LINE 圖片 12-07 08:00.png' && $imgDoc['mime_type'] === 'image/png', '圖片用收到時間命名（' . $imgDoc['original_name'] . '）');
$object = objectGet('fax/' . $pdfDoc['sha256'], 8388608);
expectFile($object !== null && $object['bytes'] === file_get_contents('/tests/fixtures/fax/禾日小館_2026-12-10.pdf'), 'PDF 原檔存進 MinIO');
expectFile(fileJob($db, 'bad000000001')['status'] === 'failed'
    && str_contains((string)fileJob($db, 'bad000000001')['last_error'], 'PDF、JPG 或 PNG'), '格式不對的檔案標失敗並寫明原因');
expectFile(fileJob($db, 'img000000003')['status'] === 'unsent' && fileJob($db, 'img000000003')['fax_id'] === null,
    '收回的圖片不下載、不保存');
expectFile(fileJob($db, 'preparing-img')['status'] === 'retry', 'LINE 尚未準備好（202）排定重試');
expectFile((int)$db->query('SELECT COUNT(*) FROM fax_documents')->fetchColumn() === 2, '只新增兩份傳真文件');
expectFile((int)$db->query('SELECT COUNT(*) FROM fax_extraction_runs')->fetchColumn() === 0, '不會自動送 AI 辨識');

[$code, $body] = workbenchGet('fax-api.php?action=review-documents');
$names = array_column(json_decode($body, true)['documents'] ?? [], 'name');
expectFile($code === 200 && in_array('禾日小館_2026-12-10.pdf', $names, true), '工作台「已保存的傳真」清單看得到 LINE 傳來的檔案');
[$code, $body] = workbenchGet('fax-api.php?action=original&id=' . $pdf['fax_id']);
expectFile($code === 200 && $body === $object['bytes'], '工作台可以開啟 LINE 傳來的原件');
[, $body] = workbenchGet('api.php');
$jobs = json_decode($body, true)['line_file_jobs'] ?? [];
$byId = array_column($jobs, 'status', 'message_id');
expectFile(($byId['bad000000001'] ?? null) === 'failed' && ($byId['preparing-img'] ?? null) === 'retry'
    && !isset($byId['img000000001']), '工作台 API 列出保存中與失敗的 LINE 檔案');
