<?php
declare(strict_types=1);

// Only the explicitly launched, isolated CLI web server can dispatch this router.
$nonce = getenv('OO_FARM_FAX_TEST_NONCE');
if (PHP_SAPI !== 'cli-server' || !is_string($nonce) || strlen($nonce) < 32
    || !hash_equals($nonce, $_SERVER['HTTP_X_FAX_TEST_NONCE'] ?? '')
    || !str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/fax-api.php?')) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/f-group-mysql/lib/fax-http.php';

final class LocalFaxTestTransport implements FaxRecognitionClient
{
    public function __construct(private string $scenario, private string $fixtureDir)
    {
    }

    public function provider(): string
    {
        return 'offline_test';
    }

    public function model(): string
    {
        return 'local-test-transport';
    }

    public function generate(string $instruction, array $parts, ?array $schema = null): array
    {
        if ($this->scenario === 'slow-success') {
            usleep(1500000);
        }
        if (in_array($this->scenario, ['timeout', 'transport_error'], true)) {
            throw new FarmAiException($this->scenario);
        }
        $payload = match ($this->scenario) {
            'invalid-json' => '{',
            'invalid-schema' => '{"unrecognized":true}',
            default => file_get_contents($this->fixtureDir . '/response.json'),
        };
        try {
            $parsed = FarmAiClient::parseResponse([
                'status' => 'completed',
                'model' => $this->model(),
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $payload]]]],
            ], $this->model(), true);
        } catch (JsonException) {
            throw new FarmAiException('invalid_response');
        }
        return $parsed + ['metadata' => []];
    }
}

faxHandleRequest(static function (): FaxRecognitionClient {
    $directory = getenv('OO_FARM_FAX_TEST_DIR');
    if (!is_string($directory) || !is_dir($directory)) {
        throw new FarmAiException('configuration');
    }
    return new LocalFaxTestTransport(trim(file_get_contents($directory . '/scenario.txt')), $directory);
});
