<?php

return [
    'enabled' => env('GMAIL_API_ENABLED', false),
    'sender_email' => env('GMAIL_SENDER_EMAIL'),
    'client_id' => env('GMAIL_OAUTH_CLIENT_ID'),
    'client_secret' => env('GMAIL_OAUTH_CLIENT_SECRET'),
    'refresh_token' => env('GMAIL_OAUTH_REFRESH_TOKEN'),
    'timeout' => env('GMAIL_API_TIMEOUT', 20),
];
