<?php
declare(strict_types=1);
require_once '/app/workbench-bootstrap.php';
require_once '/app/voice-order-fields.php';

function phoneDraft(PDO $db, string $sourceId): array|false {
    $query = $db->prepare('SELECT * FROM phone_inbox WHERE source_id = ?');
    $query->execute([$sourceId]);
    return $query->fetch();
}

function importPhoneAudio(string $date): array {
    $service = getenv('OO_FARM_WHISPER_URL');
    if (!$service) throw new DomainException('本機語音辨識服務尚未啟動。');
    $taipei = new DateTimeZone('Asia/Taipei');
    $callDate = preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $taipei) : false;
    if (!$callDate || $callDate->format('Y-m-d') !== $date) throw new DomainException('請指定實際錄音日期。');

    $audio = tmpfile();
    if ($audio === false) throw new RuntimeException('Cannot open a temporary file');
    try {
        $size = stream_copy_to_stream(STDIN, $audio, 8388609);
        if (!$size || $size > 8388608) throw new DomainException('錄音檔必須有內容且不超過 8 MB。');
        fflush($audio);
        $tmp = stream_get_meta_data($audio)['uri'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $formats = [
            'audio/mp4'=>'m4a', 'audio/x-m4a'=>'m4a', 'video/mp4'=>'m4a',
            'audio/mpeg'=>'mp3', 'audio/aac'=>'aac', 'audio/x-wav'=>'wav', 'audio/wav'=>'wav',
            'audio/ogg'=>'ogg', 'application/ogg'=>'ogg', 'audio/webm'=>'webm', 'video/webm'=>'webm',
            'audio/3gpp'=>'3gp', 'video/3gpp'=>'3gp', 'audio/amr'=>'amr',
        ];
        if (!isset($formats[$mime])) throw new DomainException('請使用 M4A、MP3、WAV、OGG、WebM 或 3GP 錄音檔。');
        $sourceId = 'SRC-PHONE-' . substr(hash('sha256', $date . ':' . hash_file('sha256', $tmp)), 0, 24);
        $db = connectFarmDatabase();
        $existing = phoneDraft($db, $sourceId);
        if ($existing) return ['existing'=>true, 'draft'=>$existing];

        $whisper = curl_init($service);
        curl_setopt_array($whisper, [
            CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>150,
            CURLOPT_POSTFIELDS=>[
                'file'=>new CURLFile($tmp, $mime, 'recording.' . $formats[$mime]),
                'response_format'=>'json',
            ],
        ]);
        $body = curl_exec($whisper);
        $status = (int)curl_getinfo($whisper, CURLINFO_RESPONSE_CODE);
        if ($body === false || $status === 503) throw new DomainException('語音服務尚未就緒或辨識逾時。請重試，或改用較短的錄音。');
        if ($status !== 200) throw new DomainException('無法辨識這個錄音檔。請確認檔案有聲音，或另存為 WAV／M4A。');
        $result = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $transcript = trim(is_string($result['text'] ?? null) ? $result['text'] : '');
        if ($transcript === '') throw new DomainException('沒有辨識到文字。請換一段較清楚的錄音。');

        $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
        $products = $db->query('SELECT sku_id, name, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
        $draft = extractVoiceOrder($transcript, $callDate, $customers, $products);
        $insert = $db->prepare('INSERT INTO phone_inbox
            (source_id, raw_text, call_date, received_at, customer_id, sku_id, quantity, source_unit, weight_kg, delivery_date, review_note)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE source_id = source_id');
        $insert->execute([$sourceId, $transcript, $date, (new DateTimeImmutable('now', $taipei))->format('Y-m-d H:i:s'),
            $draft['customer_id'], $draft['sku_id'], $draft['quantity'], $draft['source_unit'],
            $draft['weight_kg'], $draft['delivery_date'], $draft['review_note']]);
        return ['existing'=>false, 'draft'=>phoneDraft($db, $sourceId)];
    } finally {
        fclose($audio);
    }
}

try {
    $result = importPhoneAudio($argv[1] ?? '');
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (DomainException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '錄音草稿沒有寫入成功（' . get_class($e) . '）。' . PHP_EOL);
    exit(1);
}
