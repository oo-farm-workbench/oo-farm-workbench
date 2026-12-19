<?php
declare(strict_types=1);

final class FarmAiException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $httpStatus = 0,
        public readonly array $metadata = [],
    ) {
        parent::__construct($reason);
    }
}

function farmAiPrivatePath(string $path): string
{
    $resolved = realpath($path);
    if ($resolved === false) {
        throw new FarmAiException('configuration');
    }

    $normalize = static function (string $value): string {
        $value = rtrim(str_replace('\\', '/', $value), '/');
        return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($value, 'UTF-8') : $value;
    };
    $candidate = $normalize($resolved);
    $roots = [dirname(__DIR__, 2), $_SERVER['DOCUMENT_ROOT'] ?? ''];
    foreach ($roots as $root) {
        $publicRoot = $root !== '' ? realpath($root) : false;
        if ($publicRoot !== false) {
            $prefix = $normalize($publicRoot);
            if ($candidate === $prefix || str_starts_with($candidate, $prefix . '/')) {
                throw new FarmAiException('configuration');
            }
        }
    }
    return $resolved;
}

function farmAiConfigPath(): string
{
    $path = getenv('OO_FARM_AI_CONFIG');
    if (!is_string($path) || $path === '') {
        throw new FarmAiException('configuration');
    }
    $file = farmAiPrivatePath($path);
    if (!is_file($file) || !is_readable($file)) {
        throw new FarmAiException('configuration');
    }
    return $file;
}

interface FaxRecognitionClient
{
    public function provider(): string;
    public function model(): string;
    public function generate(string $instruction, array $parts, ?array $schema = null): array;
}

final class FarmAiClient implements FaxRecognitionClient
{
    public const MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/interactions';
    private const MODEL = 'gemini-3.5-flash-lite';

    private bool $sharedDailyBrief = false;

    private function __construct(private readonly array $config, private readonly string $directory, bool $sharedDailyBrief = false)
    {
        $this->sharedDailyBrief = $sharedDailyBrief;
    }

    public static function fromConfig(?string $accountingModel = null, ?string $privateConfig = null, bool $sharedDailyBrief = false): self
    {
        $file = $privateConfig === null ? farmAiConfigPath() : farmAiPrivatePath($privateConfig);

        ob_start();
        try {
            $config = @include $file;
        } catch (Throwable) {
            throw new FarmAiException('configuration');
        } finally {
            ob_end_clean();
        }
        if (is_array($config) && ($config['enabled'] ?? false) !== true) {
            throw new FarmAiException('online_disabled');
        }
        if (!is_array($config) || ($config['provider'] ?? null) !== 'gemini'
            || ($config['model'] ?? null) !== self::MODEL || ($config['endpoint'] ?? null) !== self::ENDPOINT
            || ($config['api_revision'] ?? null) !== '2026-05-20'
            || !is_string($config['api_key'] ?? null)
            || !preg_match('/^[\x21-\x7e]{16,256}$/D', $config['api_key'])
            || !extension_loaded('curl')) {
            throw new FarmAiException('configuration');
        }
        $ranges = [
            'timeout_seconds' => [1, 60],
            'max_output_tokens' => [1, 65536],
            'requests_per_minute' => [1, 1000],
            'requests_per_day' => [1, 10000],
        ];
        foreach ($ranges as $field => [$min, $max]) {
            $value = $config[$field] ?? null;
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new FarmAiException('configuration');
            }
        }
        $directory = farmAiPrivatePath(dirname($file) . '/oo-farm-ai-private');
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new FarmAiException('configuration');
        }

        if ($accountingModel !== null) {
            if (!in_array($accountingModel, ['gemini-3.5-flash-lite','gemini-3.1-flash-lite'], true)) {
                throw new FarmAiException('configuration');
            }
            $config['model'] = $accountingModel;
            $config['timeout_seconds'] = min(15, $config['timeout_seconds']);
            $config['max_output_tokens'] = min(1000, $config['max_output_tokens']);
        }
        return new self($config, $directory, $sharedDailyBrief);
    }

    public function provider(): string
    {
        return 'gemini';
    }

    public function model(): string
    {
        return $this->config['model'];
    }

    /**
     * Parts use either ['text' => string] or ['mime_type' => string, 'bytes' => string].
     * Returns the generated text, decoded JSON for a schema request, and safe usage metadata.
     */
    public function generate(string $instruction, array $parts, ?array $schema = null): array
    {
        $payload = self::requestBody($this->config['model'], $this->config['max_output_tokens'], $instruction, $parts, $schema);
        $this->reserveRequest();
        $startedAt = hrtime(true);
        $metadata = ['provider' => 'gemini', 'model' => $this->model()];
        $status = 0;
        $reason = 'provider_error';

        try {
            $handle = curl_init($this->config['endpoint']);
            if ($handle === false) {
                throw new FarmAiException('transport_error');
            }
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => min(8, $this->config['timeout_seconds']),
                CURLOPT_TIMEOUT => $this->config['timeout_seconds'],
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Api-Revision: ' . $this->config['api_revision'],
                    'x-goog-api-key: ' . $this->config['api_key'],
                ],
            ]);

            $body = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if (!is_string($body)) {
                throw new FarmAiException(curl_errno($handle) === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'transport_error');
            }
            if ($status !== 200) {
                // Only include parameter paths and canonical codes, never provider text or credentials.
                $error = json_decode($body, true, 32)['error'] ?? [];
                if (is_array($error) && preg_match('/^[A-Z_]{2,50}$/D', (string)($error['status'] ?? ''))) {
                    $metadata['provider_status'] = $error['status'];
                    foreach ((array)($error['details'] ?? []) as $detail) {
                        foreach ((array)($detail['fieldViolations'] ?? []) as $violation) {
                            $field = $violation['field'] ?? null;
                            if (is_string($field) && preg_match('/^(?:input|model|generation_config|response_format|system_instruction)(?:[.][a-z_]+|\[\d+\])*$/D', $field))
                                $metadata['invalid_fields'][] = $field;
                        }
                    }
                }
                throw new FarmAiException(match ($status) {
                    400, 422 => 'invalid_request',
                    401, 403 => 'key_or_access',
                    402 => 'billing_required',
                    404 => 'model_unavailable',
                    408, 504 => 'timeout',
                    429 => 'provider_quota',
                    500, 502, 503 => 'provider_unavailable',
                    default => 'provider_error',
                });
            }

            $response = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($response)) {
                throw new FarmAiException('invalid_response');
            }
            $metadata += self::responseMetadata($response);
            $result = self::parseResponse($response, $this->model(), $schema !== null);
            $reason = 'completed';
            return $result + ['metadata' => self::finishMetadata($metadata, $startedAt, $status)];
        } catch (JsonException) {
            $reason = 'invalid_response';
            throw new FarmAiException($reason, $status, self::finishMetadata($metadata, $startedAt, $status));
        } catch (FarmAiException $error) {
            $reason = $error->reason;
            throw new FarmAiException($reason, $status, self::finishMetadata($metadata, $startedAt, $status));
        } finally {
            $audit = self::finishMetadata($metadata, $startedAt, $status) + ['status' => $reason];
            unset($audit['request_id']);
            error_log('OO Farm AI: ' . json_encode($audit, JSON_UNESCAPED_SLASHES));
        }
    }

    public static function requestBody(string $model, int $maxTokens, string $instruction, array $parts, ?array $schema): array
    {
        $input = [];
        $fileBytes = 0;
        foreach ($parts as $part) {
            if (is_string($part['text'] ?? null)) {
                $input[] = ['type' => 'text', 'text' => $part['text']];
                continue;
            }
            $mime = $part['mime_type'] ?? '';
            $bytes = $part['bytes'] ?? null;
            if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)
                || !is_string($bytes) || $bytes === '' || ($fileBytes += strlen($bytes)) > self::MAX_FILE_BYTES) {
                throw new FarmAiException('invalid_input');
            }
            $input[] = [
                'type' => $mime === 'application/pdf' ? 'document' : 'image',
                'mime_type' => $mime,
                'data' => base64_encode($bytes),
            ];
        }
        if ($input === []) {
            throw new FarmAiException('invalid_input');
        }
        $request = [
            'model' => $model,
            'store' => false,
            'system_instruction' => $instruction,
            'input' => $input,
            'generation_config' => ['max_output_tokens' => $maxTokens, 'thinking_level' => 'minimal'],
        ];
        if ($schema !== null) {
            $request['response_format'] = ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $schema];
        }
        return $request;
    }

    public static function parseResponse(array $response, string $model, bool $structured): array
    {
        if (($response['status'] ?? '') !== 'completed' || ($response['model'] ?? '') !== $model) {
            throw new FarmAiException('incomplete_response');
        }
        $text = '';
        foreach ($response['steps'] ?? [] as $step) {
            if (($step['type'] ?? '') !== 'model_output') {
                continue;
            }
            foreach ($step['content'] ?? [] as $part) {
                if (($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                    $text .= $part['text'];
                }
            }
        }
        if (trim($text) === '') {
            throw new FarmAiException('empty_response');
        }

        return ['text' => $text, 'json' => $structured ? json_decode($text, false, 64, JSON_THROW_ON_ERROR) : null];
    }

    private static function responseMetadata(array $response): array
    {
        $usage = $response['usage'] ?? [];
        $metadata = [];
        foreach (['input', 'output', 'thought', 'total'] as $kind) {
            $key = $kind === 'total' ? 'total_tokens' : "total_{$kind}_tokens";
            $value = $usage[$key] ?? null;
            $metadata[$kind . '_tokens'] = is_int($value) && $value >= 0 ? $value : null;
        }
        $requestId = $response['id'] ?? null;
        $metadata['request_id'] = is_string($requestId) && preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $requestId) ? $requestId : null;
        return $metadata;
    }

    private static function finishMetadata(array $metadata, int|float $startedAt, int $status): array
    {
        return $metadata + ['elapsed_ms' => (int)round((hrtime(true) - $startedAt) / 1e6), 'http_status' => $status];
    }

    private function reserveRequest(): void
    {
        $lock = @fopen($this->directory . '/rate-limit.lock', 'c+b');
        if ($lock === false) {
            throw new FarmAiException('quota_unavailable');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FarmAiException('quota_unavailable');
            }
            $now = time();
            $dayStart = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('America/Los_Angeles'))
                ->setTime(0, 0)->getTimestamp();
            $path = $this->directory . '/rate-limit.json';
            [$times,$minute,$day] = self::quotaCounts($path,$now,$dayStart);
            $maxMinute=$this->config['requests_per_minute'];
            $maxDay=$this->config['requests_per_day'];
            if ($this->sharedDailyBrief) {
                $featurePath = $this->directory . '/daily-brief-rate-limit.json';
                [$featureTimes,$featureMinute,$featureDay] = self::quotaCounts($featurePath,$now,$dayStart);
                // Leave a rolling minute slot and a daily reserve for document recognition.
                $reserved = filter_var(getenv('OO_FARM_DAILY_BRIEF_FAX_RESERVE_PER_DAY'), FILTER_VALIDATE_INT,
                    ['options'=>['min_range'=>1,'max_range'=>10000]]);
                $maxMinute-=1;
                $maxDay-=$reserved===false?5:$reserved;
                if ($featureMinute>=2 || $featureDay>=20)throw new FarmAiException('local_quota');
            }
            if ($minute >= $maxMinute || $day >= $maxDay)throw new FarmAiException('local_quota');
            // Both ledgers share one lock. A partial filesystem failure only consumes capacity.
            if ($this->sharedDailyBrief)self::writeQuota($featurePath,[...$featureTimes,$now]);
            self::writeQuota($path,[...$times,$now]);
        } catch (JsonException) {
            throw new FarmAiException('quota_unavailable');
        } finally {
            fclose($lock);
        }
    }

    private static function quotaCounts(string $path,int $now,int $dayStart): array
    {
        $previous=is_file($path)?json_decode((string)@file_get_contents($path),true,32,JSON_THROW_ON_ERROR):[];
        if(!is_array($previous)||!array_is_list($previous))throw new FarmAiException('quota_unavailable');
        $times=[];$minute=0;$day=0;
        foreach($previous as $time){
            if(!is_int($time)||$time>$now)throw new FarmAiException('quota_unavailable');
            $minute+=(int)($time>$now-60);
            $day+=(int)($time>=$dayStart);
            if($time>=$dayStart||$time>$now-60)$times[]=$time;
        }
        return [$times,$minute,$day];
    }

    private static function writeQuota(string $path,array $times): void
    {
        $encoded=json_encode($times,JSON_THROW_ON_ERROR);
        $temporary=@tempnam(dirname($path),'quota-');
        if($temporary===false)throw new FarmAiException('quota_unavailable');
        try{
            if(@file_put_contents($temporary,$encoded)!==strlen($encoded)||!@rename($temporary,$path))
                throw new FarmAiException('quota_unavailable');
        }finally{
            if(is_file($temporary))@unlink($temporary);
        }
    }
}
