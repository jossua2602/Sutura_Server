<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    // "Continue with Google" for customers (GoogleAuthController). The
    // redirect URI must also be listed on the Google Cloud OAuth client.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://127.0.0.1:8000'), '/').'/api/v1/auth/google/callback'),
    ],

    // Online GCash for plan payments (App\Services\Xendit). Test keys (xnd_development_…)
    // simulate payments; live keys (xnd_production_…) move real money. No code change between them.
    'xendit' => [
        'secret_key' => env('XENDIT_SECRET_KEY'),
        'callback_token' => env('XENDIT_CALLBACK_TOKEN'),
        'base_url' => env('XENDIT_BASE_URL', 'https://api.xendit.co'),
        // Customer → shop GCash payments: SUTURA's cut of each payment before paying the shop out (0 = none).
        'order_fee_percent' => (float) env('ORDER_PAYMENT_FEE_PERCENT', 0),
    ],

    // HeiGIT openrouteservice: road km on shop cards (App\Services\RoadDistance).
    // Without a key the cards keep the straight-line distance.
    'openrouteservice' => [
        'key' => env('ORS_API_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
