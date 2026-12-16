<?php

return [
    'enabled' => env('PAYMENT_ENABLED', true),
    'provider' => env('PAYMENT_PROVIDER', 'toyyibpay'),
    'mode' => env('PAYMENT_MODE', 'sandbox'),
    'currency' => env('PAYMENT_CURRENCY', 'myr'),
    'auto_deduction_enabled' => env('PAYMENT_AUTO_DEDUCTION_ENABLED', false),
    'split_enabled' => env('PAYMENT_SPLIT_ENABLED', false),
    'checkout_per_minute' => 3,
    'platform_fee' => [
        'enabled' => env('PLATFORM_FEE_ENABLED', false),
        'mode' => env('PLATFORM_FEE_MODE', 'percentage_of_rent'),
        'rate_percent' => env('PLATFORM_FEE_RATE_PERCENT'),
        'manual_settlement_allowed' => env('PLATFORM_FEE_MANUAL_SETTLEMENT_ALLOWED', false),
    ],
    'toyyibpay' => [
        'base_url' => env('TOYYIBPAY_BASE_URL', 'https://dev.toyyibpay.com'),
        'secret_key' => env('TOYYIBPAY_SECRET_KEY'),
        'category_code' => env('TOYYIBPAY_CATEGORY_CODE'),
        'timeout' => env('TOYYIBPAY_TIMEOUT', 30),
        'connect_timeout' => env('TOYYIBPAY_CONNECT_TIMEOUT', 10),
        'callback_url' => env('TOYYIBPAY_CALLBACK_URL'),
        // Server-maintained evidence only, after independent provider confirmation.
        'split_contract' => null,
        'split_recipients' => [],
    ],
];
