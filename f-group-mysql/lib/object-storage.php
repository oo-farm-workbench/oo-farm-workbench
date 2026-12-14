<?php
declare(strict_types=1);
// S3 相容物件儲存（Coolify 上是 MinIO）。語音原檔與傳真原檔都存在這裡。
// 設定 OO_FARM_S3_ENDPOINT / BUCKET / ACCESS_KEY / SECRET_KEY 才會啟用；沒設定時呼叫端自行退回原本的做法。
// 只用 path-style + AWS Signature V4，不需要額外套件。

final class ObjectStorageException extends RuntimeException {}

function objectStorageConfig(): ?array {
    $endpoint = getenv('OO_FARM_S3_ENDPOINT');
    $bucket = getenv('OO_FARM_S3_BUCKET');
    $key = getenv('OO_FARM_S3_ACCESS_KEY');
    $secret = getenv('OO_FARM_S3_SECRET_KEY');
    if (!$endpoint || !$bucket || !$key || !$secret) return null;
    $parts = parse_url($endpoint);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
        throw new ObjectStorageException('OO_FARM_S3_ENDPOINT 格式不正確。');
    }
    return [
        'base' => $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
        'host' => $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
        'bucket' => $bucket, 'key' => $key, 'secret' => $secret,
        'region' => getenv('OO_FARM_S3_REGION') ?: 'us-east-1',
    ];
}

function objectStorageEnabled(): bool {
    return objectStorageConfig() !== null;
}

/** @return array{0:int,1:string,2:array<string,string>} 狀態碼、內容、回應標頭（小寫） */
function objectStorageRequest(string $method, string $objectKey, string $body = '', string $contentType = '',
                              int $maxBytes = 0): array {
    $config = objectStorageConfig() ?? throw new ObjectStorageException('物件儲存尚未設定。');
    if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*(?:/[A-Za-z0-9][A-Za-z0-9._-]*)*$#D', $objectKey)
        || strlen($objectKey) > 512) {
        throw new ObjectStorageException('物件名稱不合法。');
    }
    $path = '/' . rawurlencode($config['bucket']) . '/'
        . implode('/', array_map('rawurlencode', explode('/', $objectKey)));
    $now = gmdate('Ymd\THis\Z');
    $date = substr($now, 0, 8);
    $payloadHash = hash('sha256', $body);
    $headers = ['host' => $config['host'], 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $now];
    if ($contentType !== '') $headers['content-type'] = $contentType;
    ksort($headers);
    $canonicalHeaders = '';
    foreach ($headers as $name => $value) $canonicalHeaders .= $name . ':' . trim($value) . "\n";
    $signedHeaders = implode(';', array_keys($headers));
    $scope = $date . '/' . $config['region'] . '/s3/aws4_request';
    $stringToSign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n"
        . hash('sha256', "$method\n$path\n\n$canonicalHeaders\n$signedHeaders\n$payloadHash");
    $signingKey = hash_hmac('sha256', $date, 'AWS4' . $config['secret'], true);
    foreach ([$config['region'], 's3', 'aws4_request'] as $part) $signingKey = hash_hmac('sha256', $part, $signingKey, true);
    $signature = hash_hmac('sha256', $stringToSign, $signingKey);

    $requestHeaders = ['Expect:'];
    foreach ($headers as $name => $value) if ($name !== 'host') $requestHeaders[] = $name . ': ' . $value;
    $requestHeaders[] = 'Authorization: AWS4-HMAC-SHA256 Credential=' . $config['key'] . '/' . $scope
        . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

    $responseBody = '';
    $responseHeaders = [];
    $tooLarge = false;
    $curl = curl_init($config['base'] . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$responseBody, &$tooLarge, $maxBytes): int {
            // 大小上限只管成功的物件內容；錯誤回應（404 的 XML 等）只留前 64 KB。
            $ok = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE) < 300;
            $limit = $ok ? $maxBytes : 65536;
            if ($limit > 0 && strlen($responseBody) + strlen($chunk) > $limit) {
                if ($ok) { $tooLarge = true; return 0; }
                $responseBody .= substr($chunk, 0, max(0, $limit - strlen($responseBody)));
                return strlen($chunk);
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($method === 'PUT') curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    if ($method === 'HEAD') curl_setopt($curl, CURLOPT_NOBODY, true);
    $ok = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($tooLarge) throw new ObjectStorageException('物件超過允許大小。');
    if ($ok === false) throw new ObjectStorageException('物件儲存連線失敗。');
    return [$status, $responseBody, $responseHeaders];
}

function objectPut(string $objectKey, string $bytes, string $contentType): void {
    [$status] = objectStorageRequest('PUT', $objectKey, $bytes, $contentType);
    if ($status !== 200) throw new ObjectStorageException('物件寫入失敗（HTTP ' . $status . '）。');
}

/** @return array{bytes:string,type:string}|null 不存在時回傳 null */
function objectGet(string $objectKey, int $maxBytes): ?array {
    [$status, $body, $headers] = objectStorageRequest('GET', $objectKey, '', '', $maxBytes);
    if ($status === 404) return null;
    if ($status !== 200) throw new ObjectStorageException('物件讀取失敗（HTTP ' . $status . '）。');
    return ['bytes' => $body, 'type' => $headers['content-type'] ?? 'application/octet-stream'];
}

function objectDelete(string $objectKey): void {
    [$status] = objectStorageRequest('DELETE', $objectKey);
    if ($status !== 204 && $status !== 200 && $status !== 404) {
        throw new ObjectStorageException('物件刪除失敗（HTTP ' . $status . '）。');
    }
}
