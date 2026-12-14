<?php
declare(strict_types=1);
require_once __DIR__ . '/phone-audio-lib.php';

function importPhoneAudio(string $date): array {
    if (!getenv('OO_FARM_WHISPER_URL')) throw new DomainException('本機語音辨識服務尚未啟動。');
    $taipei = new DateTimeZone('Asia/Taipei');
    $callDate = preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $taipei) : false;
    if (!$callDate || $callDate->format('Y-m-d') !== $date) throw new DomainException('請指定實際錄音日期。');

    $audio = tmpfile();
    if ($audio === false) throw new RuntimeException('Cannot open a temporary file');
    try {
        $size = stream_copy_to_stream(STDIN, $audio, PHONE_AUDIO_MAX_BYTES + 1);
        if (!$size || $size > PHONE_AUDIO_MAX_BYTES) throw new DomainException('錄音檔必須有內容且不超過 8 MB。');
        fflush($audio);
        $tmp = stream_get_meta_data($audio)['uri'];
        [$mime, $extension] = phoneAudioFormat($tmp);
        $sourceId = 'SRC-PHONE-' . substr(hash('sha256', $date . ':' . hash_file('sha256', $tmp)), 0, 24);
        $db = connectFarmDatabase();
        $existing = phoneDraft($db, $sourceId);
        if ($existing) return ['existing'=>true, 'draft'=>$existing];

        try {
            $audioKey = storeVoiceAudio('voice/phone/' . $sourceId, $tmp, $mime);
        } catch (ObjectStorageException $e) {
            throw new DomainException('錄音檔存不進物件儲存，請稍後再試。');
        }
        try {
            $transcript = transcribeAudio($tmp, $mime, $extension);
        } catch (TranscriptionUnavailable $e) {
            throw new DomainException($e->getMessage());
        }
        savePhoneDraft($db, $sourceId, $transcript, $callDate,
            (new DateTimeImmutable('now', $taipei))->format('Y-m-d H:i:s'), $audioKey);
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
