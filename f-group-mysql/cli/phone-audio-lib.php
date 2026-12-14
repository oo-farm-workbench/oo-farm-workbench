<?php
declare(strict_types=1);
// 電話錄音與 LINE 語音共用：判斷格式 → 送語音辨識服務 → 擷取欄位 → 寫入 phone_inbox 草稿。
require_once '/app/workbench-bootstrap.php';
require_once '/app/voice-order-fields.php';

const PHONE_AUDIO_MAX_BYTES = 8388608;

/** 語音服務暫時無法使用（逾時、503、連線失敗），稍後重試可能成功。 */
class TranscriptionUnavailable extends RuntimeException {}

function phoneDraft(PDO $db, string $sourceId): array|false {
    $query = $db->prepare('SELECT * FROM phone_inbox WHERE source_id = ?');
    $query->execute([$sourceId]);
    return $query->fetch();
}

/** 回傳副檔名；不支援的格式丟 DomainException。 */
function phoneAudioFormat(string $path): array {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $formats = [
        'audio/mp4'=>'m4a', 'audio/x-m4a'=>'m4a', 'video/mp4'=>'m4a',
        'audio/mpeg'=>'mp3', 'audio/aac'=>'aac', 'audio/x-wav'=>'wav', 'audio/wav'=>'wav',
        'audio/ogg'=>'ogg', 'application/ogg'=>'ogg', 'audio/webm'=>'webm', 'video/webm'=>'webm',
        'audio/3gpp'=>'3gp', 'video/3gpp'=>'3gp', 'audio/amr'=>'amr',
    ];
    if (!isset($formats[$mime])) throw new DomainException('請使用 M4A、MP3、WAV、OGG、WebM 或 3GP 錄音檔。');
    return [$mime, $formats[$mime]];
}

/**
 * 呼叫語音辨識服務。預設是 compose 的 whisper.cpp（/inference）；
 * 若設定 OO_FARM_STT_API_KEY / OO_FARM_STT_MODEL，也可指向 OpenAI 相容的 /v1/audio/transcriptions。
 */
function transcribeAudio(string $path, string $mime, string $extension): string {
    $service = getenv('OO_FARM_WHISPER_URL');
    if (!$service) throw new TranscriptionUnavailable('語音辨識服務尚未設定（OO_FARM_WHISPER_URL）。');
    $fields = ['file'=>new CURLFile($path, $mime, 'recording.' . $extension), 'response_format'=>'json'];
    $headers = [];
    if ($model = getenv('OO_FARM_STT_MODEL')) {
        $fields += ['model'=>$model, 'language'=>'zh', 'prompt'=>'這是一段繁體中文的臺灣農產採購訂單。'];
    }
    if ($key = getenv('OO_FARM_STT_API_KEY')) $headers[] = 'Authorization: Bearer ' . $key;
    $whisper = curl_init($service);
    curl_setopt_array($whisper, [
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>150,
        CURLOPT_POSTFIELDS=>$fields, CURLOPT_HTTPHEADER=>$headers,
    ]);
    $body = curl_exec($whisper);
    $status = (int)curl_getinfo($whisper, CURLINFO_RESPONSE_CODE);
    if ($body === false || $status === 503 || $status === 429 || $status >= 500) {
        throw new TranscriptionUnavailable('語音服務尚未就緒或辨識逾時。請重試，或改用較短的錄音。');
    }
    if ($status !== 200) throw new DomainException('無法辨識這個錄音檔。請確認檔案有聲音，或另存為 WAV／M4A。');
    $result = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    $transcript = trim(is_string($result['text'] ?? null) ? $result['text'] : '');
    if ($transcript === '') throw new DomainException('沒有辨識到文字。請換一段較清楚的錄音。');
    return $transcript;
}

/** 擷取欄位並寫入 phone_inbox；同一 source_id 已存在時不覆寫。 */
function savePhoneDraft(PDO $db, string $sourceId, string $transcript, DateTimeImmutable $callDate,
                        string $receivedAt): void {
    $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
    $products = $db->query('SELECT sku_id, name, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
    $draft = extractVoiceOrder($transcript, $callDate, $customers, $products);
    $db->prepare('INSERT INTO phone_inbox
        (source_id, raw_text, call_date, received_at, customer_id, sku_id, quantity, source_unit, weight_kg, delivery_date, review_note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE source_id = source_id')
        ->execute([$sourceId, $transcript, $callDate->format('Y-m-d'), $receivedAt,
            $draft['customer_id'], $draft['sku_id'], $draft['quantity'], $draft['source_unit'],
            $draft['weight_kg'], $draft['delivery_date'], $draft['review_note']]);
}
