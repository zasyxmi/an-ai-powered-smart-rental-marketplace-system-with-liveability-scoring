<?php

return [
    'provider' => env('LLM_PROVIDER', 'deepseek'),
    'api_key' => env('LLM_API_KEY'),
    'base_url' => env('LLM_BASE_URL', 'https://api.deepseek.com'),
    'model' => env('LLM_MODEL', 'deepseek-flash'),
    'timeout' => env('LLM_TIMEOUT', 30),
    'max_tokens' => env('LLM_MAX_TOKENS', 300),
    'temperature' => env('LLM_TEMPERATURE', 0.2),
    'thinking_enabled' => env('LLM_THINKING_ENABLED', false),
];
