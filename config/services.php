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
    'bmsc' => [
        'user' => env('BANCO_QR_USER'),
        'password' => env('BANCO_QR_PASSWORD'),
        'url' => env('BANCO_QR_URL'),
        'callback' => env('BANCO_QR_CALLBACK'),
    ],
    'api' => [
        'url' => env('API_BASE_URL', 'https://erptotems.ddev.site/api'),
        'token' => env('API_TOKEN'),
    ],
    // config/services.php
    'motor_impositivo_old' => [
        'url' => env('MOTOR_IMPOSITIVO_URL', 'http://10.0.0.32:8085/api/vntTxn'),
        'url_revision' => env('MOTOR_IMPOSITIVO_URL_REVISION', 'http://10.0.0.32:8085/api/vntTxnSias'),
        'user' => env('MOTOR_IMPOSITIVO_USER', 'FALTA'),
        'password' => env('MOTOR_IMPOSITIVO_PASSWORD', '2026'),
    ],
    'motor_impositivo' => [
        'url' => env('MOTOR_IMPOSITIVO_URL', 'http://10.0.0.32:8085/api/vntTxn'),
        'url_revision' => env('MOTOR_IMPOSITIVO_URL_REVISION', 'http://10.0.0.32:8085/api/vntTxnSias'),
        'user' => env('MOTOR_IMPOSITIVO_USER'),
        'password' => env('MOTOR_IMPOSITIVO_PASSWORD'),
        'verify_tls' => env('MOTOR_IMPOSITIVO_VERIFY_TLS', false),
        'moneda' => env('MOTOR_IMPOSITIVO_MONEDA', 'BOL'),
        'sucursal' => env('MOTOR_IMPOSITIVO_SUCURSAL', 'cbacen'),
        'unidad' => env('MOTOR_IMPOSITIVO_UNIDAD', 'Und'),
    ],

];
