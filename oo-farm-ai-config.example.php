<?php
declare(strict_types=1);

return [
    'enabled' => false,
    'provider' => 'gemini',
    'api_key' => '',
    'model' => 'gemini-3.5-flash-lite',
    'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/interactions',
    'api_revision' => '2026-05-20',
    'timeout_seconds' => 45,
    'max_output_tokens' => 4096,
    'requests_per_minute' => 2,
    'requests_per_day' => 10,
];
