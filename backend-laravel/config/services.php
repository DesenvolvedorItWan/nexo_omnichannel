<?php

return [
    'flow' => [
        'hosts' => array_filter(array_map('trim', explode(',', (string) env('NEXO_FLOW_HOSTS', '')))),
        'mysql_ca' => env('NEXO_FLOW_MYSQL_CA'),
        'rest' => env('NEXO_FLOW_REST', false),
        'bot' => env('NEXO_FLOW_BOT', false),
        'sheets' => env('NEXO_FLOW_SHEETS', false),
        'mysql' => env('NEXO_FLOW_MYSQL', false),
        'morpheus' => env('NEXO_FLOW_MORPHEUS', false),
        'genesys' => env('NEXO_FLOW_GENESYS', false),
        'write' => env('NEXO_FLOW_WRITE', false),
    ],

    'entra' => [
        'tenant' => strtolower((string) env('ENTRA_TENANT_ID')),
        'client' => strtolower((string) env('ENTRA_CLIENT_ID')),
        'secret' => env('ENTRA_CLIENT_SECRET'),
    ],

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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
