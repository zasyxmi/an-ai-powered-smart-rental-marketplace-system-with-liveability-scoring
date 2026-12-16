<?php

return [
    'enabled' => env('PAYMENT_REMINDERS_ENABLED', false),
    'in_app_enabled' => env('PAYMENT_REMINDER_IN_APP_ENABLED', true),
    'email_enabled' => env('PAYMENT_REMINDER_EMAIL_ENABLED', false),
    'timezone' => 'Asia/Kuala_Lumpur',
    'queue' => 'payment-reminders',
];
