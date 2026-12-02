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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT'),
    ],

    'paystack_base_url' => 'https://api.paystack.co/bank',

    'sms' => [
        'default' => env('SMS_PROVIDER', 'termii'),
    ],

    'africastalking' => [
        'username' => env('AFRICASTALKING_USERNAME'),
        'api_key' => env('AFRICASTALKING_API_KEY'),
        'sender_id' => env('AFRICASTALKING_SENDER_ID'),
        'senderId' => env('AFRICASTALKING_SENDER_ID'),
        'url' => 'https://api.africastalking.com/version1/messaging/bulk',
    ],

    'termii' => [
        'api_key' => env('TERMII_API_KEY'),
        'sender_id' => env('TERMII_SENDER_ID'),
        'sender_id_default' => env('TERMII_DEFAULT_SENDER_ID'),
    ],

    'imagekit' => [
        'public_key' => env('IMAGEKIT_PUBLIC_KEY'),
        'private_key' => env('IMAGEKIT_PRIVATE_KEY'),
        'endpoint_key' => env('IMAGEKIT_URL_ENDPOINT'),
    ],

    'payment' => [
        'api_key' => env('TRAVI_PAYMENT_KEY'),
        'api_secret' => env('TRAVI_PAYMENT_SECRET'),
        'header_value' => env('TRAVI_PAYMENT_HEADER_VALUE'),
        'url' => env('TRAVI_PAYMENT_URL'),
    ],

    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'hotel_management' => [
        'url' => env('HOTEL_MANAGEMENT_URL'),
        'timeout' => (int) env('HOTEL_MANAGEMENT_TIMEOUT', 5),
    ],
];
