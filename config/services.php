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

    // Payment gateway: "fake" (local, no network) or "stripe".
    'payments' => [
        'driver' => env('PAYMENT_DRIVER', 'fake'),
        'currency' => env('PAYMENT_CURRENCY', 'USD'),
        // Shared secret used to sign webhooks (X-Signature header).
        'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET', ''),
        'webhook_tolerance' => (int) env('PAYMENT_WEBHOOK_TOLERANCE', 300),
        'stripe' => [
            'secret' => env('STRIPE_SECRET', ''),
            'base_url' => env('STRIPE_BASE_URL', 'https://api.stripe.com/v1'),
        ],
    ],

    // SMS: "log" (writes to laravel.log) or "twilio".
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'twilio' => [
            'sid' => env('TWILIO_SID', ''),
            'token' => env('TWILIO_TOKEN', ''),
            'from' => env('TWILIO_FROM', ''),
        ],
    ],

    'exchange_rates' => [
        'base_url' => env('EXCHANGE_RATES_URL', 'https://api.frankfurter.dev/v1'),
    ],

];
