<?php
declare(strict_types=1);
// LINE 語音轉寫 worker：從 line_audio_jobs 取出待處理語音 → 向 LINE 下載音檔 → 存進 MinIO → 轉寫 → 寫入 phone_inbox 草稿。
// 同一個 worker 也處理 line_file_jobs：LINE 傳來的圖片／PDF 存成傳真文件（見 line-file-lib.php）。
// 用法：php /tools/process-line-audio.php          處理目前所有到期的工作後結束（適合排程）
//       php /tools/process-line-audio.php --loop   常駐，每 OO_FARM_LINE_AUDIO_POLL_SECONDS 秒檢查一次
require_once __DIR__ . '/phone-audio-lib.php';
require_once __DIR__ . '/line-file-lib.php';
// 轉寫完成後 push 辨識內容給傳語音的客戶（lib/voice-order-ack.php）；舊映像沒有這個檔就略過。
if (is_file(WORKBENCH_ROOT . '/lib/voice-order-ack.php')) require_once WORKBENCH_ROOT . '/lib/voice-order-ack.php';

const LINE_AUDIO_MAX_ATTEMPTS = 5;

/** LINE 端暫時拿不到內容（202 準備中、5xx、網路錯誤），稍後重試。 */
class LineContentNotReady extends RuntimeException {}

function lineAudioObjectKey(string $messageId): string {
    return 'voice/line/' . $messageId;
}

function lineAudioMaxMs(): int {
    return max(1000, (int)(getenv('OO_FARM_LINE_AUDIO_MAX_SECONDS') ?: 180) * 1000);
}

/** 下載 LINE 使用者傳來的內容（語音、圖片、檔案）到暫存檔，回傳檔案 handle。$label 只用在錯誤訊息。 */
function downloadLineContent(string $messageId, string $label = '語音') {
    $token = getenv('OO_FARM_LINE_CHANNEL_ACCESS_TOKEN');
    if (!$token) throw new LineContentNotReady('尚未設定 OO_FARM_LINE_CHANNEL_ACCESS_TOKEN。');
    $base = rtrim(getenv('OO_FARM_LINE_DATA_API') ?: 'https://api-data.line.me', '/');
    $file = tmpfile();
    if ($file === false) throw new RuntimeException('Cannot open a temporary file');
    $size = 0;
    $curl = curl_init($base . '/v2/bot/message/' . rawurlencode($messageId) . '/content');
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER=>['Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>60, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_WRITEFUNCTION=>function ($curl, string $chunk) use ($file, &$size): int {
            $size += strlen($chunk);
            if ($size > PHONE_AUDIO_MAX_BYTES) return 0; // 中止下載
            return fwrite($file, $chunk) === false ? 0 : strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($size > PHONE_AUDIO_MAX_BYTES) { fclose($file); throw new DomainException($label . '檔超過 8 MB' . ($label === '語音' ? '，未轉寫。' : '，未保存。')); }
    if ($ok === false || $status === 202 || $status === 429 || $status >= 500) {
        fclose($file);
        throw new LineContentNotReady('LINE 內容暫時無法下載（HTTP ' . $status . '）。');
    }
    if ($status === 401 || $status === 403) { fclose($file); throw new LineContentNotReady('LINE access token 無效（HTTP ' . $status . '）。'); }
    if ($status !== 200) { fclose($file); throw new DomainException('LINE 找不到這則' . $label . '（可能已過期或被收回，HTTP ' . $status . '）。'); }
    if ($size === 0) { fclose($file); throw new DomainException('LINE 回傳的' . $label . '檔是空的。'); }
    fflush($file);
    return $file;
}

/** 取出一筆到期工作並標記為 processing；沒有工作時回傳 null。 */
function claimLineAudioJob(PDO $db): ?array {
    $db->beginTransaction();
    $job = $db->query("SELECT * FROM line_audio_jobs
        WHERE (status IN ('queued','retry') AND next_attempt_at <= NOW())
           OR (status = 'processing' AND locked_at < NOW() - INTERVAL 10 MINUTE)
        ORDER BY received_at, message_id LIMIT 1 FOR UPDATE SKIP LOCKED")->fetch();
    if (!$job) { $db->commit(); return null; }
    $db->prepare("UPDATE line_audio_jobs SET status = 'processing', attempts = attempts + 1, locked_at = NOW()
        WHERE message_id = ?")->execute([$job['message_id']]);
    $db->commit();
    $job['attempts'] = (int)$job['attempts'] + 1;
    return $job;
}

function finishLineAudioJob(PDO $db, array $job, string $status, ?string $error = null): void {
    $delay = min(3600, 30 * 2 ** max(0, $job['attempts'] - 1)); // 30s, 60s, 120s ...
    $db->prepare("UPDATE line_audio_jobs SET status = ?, last_error = ?, locked_at = NULL,
            next_attempt_at = NOW() + INTERVAL ? SECOND
        WHERE message_id = ? AND status = 'processing'")
        ->execute([$status, $error === null ? null : mb_substr($error, 0, 300), $delay, $job['message_id']]);
}

function processLineAudioJob(PDO $db, array $job): string {
    $taipei = new DateTimeZone('Asia/Taipei');
    try {
        if ($job['duration_ms'] !== null && (int)$job['duration_ms'] > lineAudioMaxMs()) {
            throw new DomainException('語音長度超過 ' . intdiv(lineAudioMaxMs(), 1000) . ' 秒，請改請客戶分段或打字。');
        }
        $file = downloadLineContent($job['message_id']);
        try {
            $tmp = stream_get_meta_data($file)['uri'];
            [$mime, $extension] = phoneAudioFormat($tmp);
            // 先存原始語音再轉寫：LINE 的內容會過期，存好之後就算轉寫失敗也還有原檔。
            $audioKey = storeVoiceAudio(lineAudioObjectKey($job['message_id']), $tmp, $mime);
            $transcript = transcribeAudio($tmp, $mime, $extension);
        } finally {
            fclose($file);
        }
        $receivedAt = new DateTimeImmutable($job['received_at'], $taipei);
        $db->beginTransaction();
        $current = $db->prepare('SELECT status FROM line_audio_jobs WHERE message_id = ? FOR UPDATE');
        $current->execute([$job['message_id']]);
        if ($current->fetchColumn() !== 'processing') { // 轉寫期間被收回：草稿不寫，原始語音也刪掉
            $db->commit();
            if ($audioKey !== null) objectDelete($audioKey);
            return 'skipped';
        }
        savePhoneDraft($db, $job['source_id'], $transcript,
            DateTimeImmutable::createFromFormat('!Y-m-d', $receivedAt->format('Y-m-d'), $taipei),
            $job['received_at'], $audioKey);
        finishLineAudioJob($db, $job, 'done');
        $db->commit();
        // 語音的 replyToken 多半已過期：改用 push 回辨識內容（只推給傳這則語音的人、每則最多一次）。失敗不影響草稿。
        if (function_exists('voiceOrderAck')) {
            try { voiceOrderAck($db, $job['source_id']); }
            catch (Throwable $e) { error_log('LINE voice order ack skipped: ' . get_class($e)); }
        }
        return 'done';
    } catch (LineContentNotReady | TranscriptionUnavailable | ObjectStorageException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $status = $job['attempts'] >= LINE_AUDIO_MAX_ATTEMPTS ? 'failed' : 'retry';
        finishLineAudioJob($db, $job, $status, $e->getMessage());
        return $status;
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        finishLineAudioJob($db, $job, 'failed', $e->getMessage());
        return 'failed';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $status = $job['attempts'] >= LINE_AUDIO_MAX_ATTEMPTS ? 'failed' : 'retry';
        finishLineAudioJob($db, $job, $status, '系統錯誤（' . get_class($e) . '）');
        return $status;
    }
}

function runLineAudioQueue(PDO $db): int {
    $count = 0;
    while ($job = claimLineAudioJob($db)) {
        $result = processLineAudioJob($db, $job);
        echo json_encode(['message_id'=>$job['message_id'], 'source_id'=>$job['source_id'], 'result'=>$result],
            JSON_UNESCAPED_UNICODE) . PHP_EOL;
        $count++;
    }
    return $count;
}

$loop = in_array('--loop', $argv, true);
$pause = max(2, (int)(getenv('OO_FARM_LINE_AUDIO_POLL_SECONDS') ?: 10));
do {
    try {
        $db = connectFarmDatabase();
        runLineAudioQueue($db);
        runLineFileQueue($db);
    } catch (Throwable $e) {
        fwrite(STDERR, 'LINE 語音佇列暫時無法處理（' . get_class($e) . '）。' . PHP_EOL);
        if (!$loop) exit(1);
    }
    if ($loop) sleep($pause);
} while ($loop);
