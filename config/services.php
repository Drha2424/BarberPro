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

    // Brevo HTTPS API. Dipakai saat MAIL_MAILER=brevo. Jangan commit API key asli.
    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'timeout' => (int) env('BREVO_TIMEOUT', 10),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Midtrans Core API (QRIS dinamis). Semua kunci dari .env, tidak ada yang
    | di-hardcode. MIDTRANS_IS_PRODUCTION=false memakai sandbox.
    */
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        // Signature Secret Key (Dashboard > Settings > Access Keys). Sejak
        // 28 Okt 2026 bisa berbeda dari server key; kosong = pakai server key.
        'signature_key' => env('MIDTRANS_SIGNATURE_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'sandbox_url' => 'https://api.sandbox.midtrans.com',
        'production_url' => 'https://api.midtrans.com',
        'qris_acquirer' => env('MIDTRANS_QRIS_ACQUIRER', 'gopay'),
        // Midtrans menyarankan minimal 15 menit agar scheduler expiry andal.
        'expiry_minutes' => (int) env('MIDTRANS_EXPIRY_MINUTES', 15),
        'timeout' => (int) env('MIDTRANS_TIMEOUT', 15),
    ],

];
