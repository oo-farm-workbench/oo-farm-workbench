<?php
declare(strict_types=1);

// Coolify 部署用的 AI 設定（OO_FARM_AI_CONFIG 指向這個檔案）。
// 金鑰不進 repository：從 Coolify 環境變數 OO_FARM_GEMINI_API_KEY 讀取，沒填就維持停用。
// 速率上限是本機額度檔的保護，數字要低於 Google 對這把 key 的實際額度。
$key = getenv('OO_FARM_GEMINI_API_KEY');
$key = is_string($key) ? trim($key) : '';
$int = static function (string $name, int $default): int {
    $value = getenv($name);
    return is_string($value) && preg_match('/^\d+$/D', $value) ? (int)$value : $default;
};

return [
    'enabled' => $key !== '',
    'provider' => 'gemini',
    'api_key' => $key,
    'model' => 'gemini-3.5-flash-lite',
    'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/interactions',
    'api_revision' => '2026-05-20',
    'timeout_seconds' => 45,
    'max_output_tokens' => 4096,
    'requests_per_minute' => $int('OO_FARM_AI_REQUESTS_PER_MINUTE', 10),
    'requests_per_day' => $int('OO_FARM_AI_REQUESTS_PER_DAY', 500),
];
