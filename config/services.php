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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'chatonclick' => [
        'url'              => env('CHATONCLICK_URL', 'https://chatonclick.com'),
        'appkey'           => env('CHATONCLICK_APPKEY'),
        'authkey'          => env('CHATONCLICK_AUTHKEY'),
        'template_name'    => env('CHATONCLICK_TEMPLATE_NAME', null),
        'template_lang'    => env('CHATONCLICK_TEMPLATE_LANG', 'en_US'),
        'public_base_url'  => env('CHATONCLICK_PUBLIC_BASE_URL', env('APP_PUBLIC_URL', 'https://pos.indianpetcompany.com')),
    ],

    'followup_sync' => [
        'enabled'      => env('FOLLOWUP_SYNC_ENABLED', true),
        'url'          => env('FOLLOWUP_API_URL', env('INDIAN_PET_SYNC_URL', 'https://urban.indianpetcompany.com/api/v1/internal/pos-sync/bill')),
        'customer_url' => env('FOLLOWUP_CUSTOMER_API_URL'),
        'token'        => env('FOLLOWUP_SYNC_TOKEN', env('INTERNAL_SYNC_TOKEN')),
        'allowed_ips'  => array_filter(array_map('trim', explode(',', env('INTERNAL_SYNC_ALLOWED_IPS', '127.0.0.1,::1,*')))),
    ],

    'coupons' => [
        'auto_whatsapp_enabled' => env('COUPON_AUTO_WHATSAPP_ENABLED', false),
    ],

];

