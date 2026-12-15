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

    /*
    | IRD CBMS (Central Billing Monitoring System). `simulation` never touches
    | the network; `live` posts to base_url (/api/bill, /api/billreturn).
    | Per-company credentials live in the tenant DB, not here.
    */
    'cbms' => [
        'mode' => env('CBMS_MODE', 'simulation'),
        'base_url' => env('CBMS_BASE_URL', 'https://cbapi.ird.gov.np'),
        'timeout' => (int) env('CBMS_TIMEOUT', 30),
    ],

];
