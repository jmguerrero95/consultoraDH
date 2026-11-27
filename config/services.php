<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'webpush' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL', 'https://localhost')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        /*
         * Telegram sends this value back in `X-Telegram-Bot-Api-Secret-Token`.
         * The webhook fails closed when it is not configured: an endpoint that
         * accepts an unauthenticated POST is an endpoint anybody can make the
         * bot act through.
         */
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
    ],

    'samuel' => [
        'base_url' => env('SAMUEL_BASE_URL', 'http://64.79.71.234/Samuel/'),
        'username' => env('SAMUEL_USERNAME'),
        'password' => env('SAMUEL_PASSWORD'),
        'aliada_id' => env('SAMUEL_ALIADA_ID'),
        'timeout_seconds' => (int) env('SAMUEL_TIMEOUT_SECONDS', 15),
    ],
];
