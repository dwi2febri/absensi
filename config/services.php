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

    'employee_sso' => [
        'enabled' => env('EMPLOYEE_SSO_ENABLED', false),
        'url' => env('EMPLOYEE_SSO_URL', 'https://devsso.bkkjateng.co.id'),
        'app' => env('EMPLOYEE_SSO_APP', 'ruang_hadir'),
        'token' => env('EMPLOYEE_SSO_APP_TOKEN'),
        'ca_bundle' => env('EMPLOYEE_SSO_CA_BUNDLE'),
    ],

    'fcm' => [
        'enabled' => (bool) env('FCM_ENABLED', false),
        'project_id' => env('FCM_PROJECT_ID', 'semar-push'),
        'credentials_path' => env('FCM_CREDENTIALS_PATH'),
    ],

    'apns' => [
        'enabled' => (bool) env('APNS_ENABLED', false),
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        'key_path' => env('APNS_KEY_PATH'),
        'bundle_id' => env('APNS_BUNDLE_ID', 'co.id.bkkjateng.semar.ios'),
        'queue_connection' => env('APNS_QUEUE_CONNECTION', 'database'),
    ],

];
