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

    'discord' => [
        'webhook_url' => env('DISCORD_FEEDBACK_WEBHOOK'),
        'bot_token' => env('DISCORD_BOT_TOKEN'),
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect_uri' => env('DISCORD_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/') . '/auth/discord/callback'),
        'live_channel_id' => env('DISCORD_LIVE_CHANNEL_ID'),
        'live_webhook_url' => env('DISCORD_LIVE_WEBHOOK_URL'),
        'live_ping_role_id' => env('DISCORD_LIVE_PING_ROLE_ID'),
        'dept_role_ids' => [
            'LSPD' => env('DISCORD_ROLE_LSPD'),
            'LSSD' => env('DISCORD_ROLE_LSSD', env('DISCORD_ROLE_BCSO')),
            'BCSO' => env('DISCORD_ROLE_BCSO'),
            'SASP' => env('DISCORD_ROLE_SASP'),
            'SAPR' => env('DISCORD_ROLE_SAPR'),
        ],
    ],

    'google_analytics' => [
        'id' => env('GA_MEASUREMENT_ID', env('VITE_GA_MEASUREMENT_ID')),
    ],

    'youtube_websub' => [
        'secret' => env('YOUTUBE_WEBSUB_SECRET'),
        'lease_seconds' => (int) env('YOUTUBE_WEBSUB_LEASE_SECONDS', 432000),
    ],

    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', env('APP_URL', 'mailto:admin@example.com')),
    ],

];
