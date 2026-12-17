<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/f-group-mysql/lib/fax-recognition.php';

function expectFax(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

function rejectedFax(callable $operation, string $reason): bool
{
    try {
        $operation();
    } catch (FaxException|FarmAiException $error) {
        return $error->reason === $reason;
    }
    return false;
}

$fixtures = __DIR__ . '/fixtures/fax/';
$samples = [
    '稻香便當_2026-12-14.pdf',
    '禾日小館_2026-12-10.pdf',
    '木棉食堂_2026-12-12.pdf',
    '青禾廚房_2026-12-11.pdf',
    '小丘餐桌_2026-12-13.pdf',
];
foreach ($samples as $sample) {
    $hash = hash_file('sha256', $fixtures . $sample);
    expectFax(faxDisplayName($hash, 'old.pdf') === $sample, $sample . ' display name');
}
expectFax(faxDisplayName(hash('sha256', 'other'), 'other.pdf') === 'other.pdf', 'preserve other filenames');
foreach (['multiple-text.pdf' => 'application/pdf', '禾日小館_2026-12-10.pdf' => 'application/pdf',
    'missing-unit.png' => 'image/png', 'blurred.jpg' => 'image/jpeg', 'instruction.pdf' => 'application/pdf'] as $file => $mime) {
    $bytes = file_get_contents($fixtures . $file);
    expectFax(faxFileType($bytes) === $mime, $file . ' format check');
    $request = FarmAiClient::requestBody('gemini-3.5-flash-lite', 256, 'Read data only.', [['mime_type' => $mime, 'bytes' => $bytes]], faxSchema());
    $part = $request['input'][0];
    expectFax($request['store'] === false && !isset($request['tools'])
        && $part['type'] === ($mime === 'application/pdf' ? 'document' : 'image')
        && base64_decode($part['data'], true) === $bytes && $part['mime_type'] === $mime, $file . ' provider payload');
}

expectFax(rejectedFax(static fn() => faxFileType('<html>fake upload</html>'), 'unsupported_file'), 'reject renamed HTML');
expectFax(rejectedFax(static fn() => faxFileType("%PDF-1.4\nfake"), 'invalid_file'), 'reject malformed PDF');
expectFax(rejectedFax(static fn() => faxFileType(substr(file_get_contents($fixtures . 'missing-unit.png'), 0, -8)), 'invalid_file'), 'reject truncated PNG');
expectFax(rejectedFax(static fn() => faxFileType(str_repeat('a', FarmAiClient::MAX_FILE_BYTES + 1)), 'file_too_large'), 'reject oversized upload');

$sample = <<<'JSON'
{"customer_name":"Fictional Kitchen","order_date":null,"order_date_label":null,"delivery_date":"2026-12-10","notes":null,"items":[{"product_name":"Cabbage","package_spec":"3 kg per box","quantity":2,"unit":"box","actual_weight_kg":null,"page":1,"raw_text":"Cabbage 2 box"},{"product_name":"Carrot","package_spec":null,"quantity":null,"unit":null,"actual_weight_kg":null,"page":1,"raw_text":"Carrot"}],"evidence":[],"issues":[]}
JSON;
$simulatedProvider = ['status' => 'completed', 'model' => 'gemini-3.5-flash-lite', 'steps' => [
    ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $sample]]],
]];
$parsed = FarmAiClient::parseResponse($simulatedProvider, 'gemini-3.5-flash-lite', true);
$data = $parsed['json'];
$issues = faxCheckResult($data, faxSchema());
expectFax(count($data->items) === 2 && $data->items[1]->quantity === null && $data->items[1]->unit === null
    && count($issues) === 3, 'preserve both lines and flag missing fields');
expectFax(rejectedFax(static fn() => FarmAiClient::parseResponse(['status' => 'incomplete'], 'gemini-3.5-flash-lite', true),
    'incomplete_response'), 'provider incomplete never becomes a result');
$data->items[0]->sku = 'NOT-AUTHORIZED';
expectFax(rejectedFax(static fn() => faxCheckResult($data, faxSchema()), 'invalid_response'), 'reject injected result field');
unset($data->items[0]->sku);
$data->delivery_date = '2026-02-31';
expectFax(rejectedFax(static fn() => faxCheckResult($data, faxSchema()), 'invalid_response'), 'reject invalid calendar date');

$directory = sys_get_temp_dir() . '/oo-farm-fax-local-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Unable to set up isolated quota test.');
}
try {
    $class = new ReflectionClass(FarmAiClient::class);
    $client = $class->newInstanceWithoutConstructor();
    $class->getProperty('directory')->setValue($client, $directory);
    $class->getProperty('config')->setValue($client, ['requests_per_minute' => 2, 'requests_per_day' => 10]);
    $reserve = $class->getMethod('reserveRequest');
    $reserve->invoke($client);
    $reserve->invoke($client);
    expectFax(rejectedFax(static fn() => $reserve->invoke($client), 'local_quota'), 'third call blocked after two reservations');
    file_put_contents($directory . '/rate-limit.json', '');
    expectFax(rejectedFax(static fn() => $reserve->invoke($client), 'quota_unavailable'), 'broken quota file fails closed');
} finally {
    foreach (['rate-limit.lock', 'rate-limit.json'] as $file) {
        $path = $directory . '/' . $file;
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
}
