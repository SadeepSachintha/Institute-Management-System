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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY', 'usd'),
        'allow_sandbox_payments' => (bool) env('ALLOW_SANDBOX_PAYMENTS', false),
    ],

    'keycloak' => [
        'client_id' => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect' => env('KEYCLOAK_REDIRECT_URI'),
        'base_url' => env('KEYCLOAK_BASE_URL'),
        'realms' => env('KEYCLOAK_REALM'),
        'allowed_redirect_uris' => array_values(array_filter(array_map('trim', explode(',', (string) env('KEYCLOAK_ALLOWED_REDIRECT_URIS', ''))))),
        'allowed_post_login_redirects' => array_values(array_filter(array_map('trim', explode(',', (string) env('KEYCLOAK_ALLOWED_POST_LOGIN_REDIRECTS', '/dashboard,/profile'))))),
        'jwks_cache_ttl' => (int) env('KEYCLOAK_JWKS_CACHE_TTL', 3600),
        'allow_mock' => (bool) env('KEYCLOAK_ALLOW_MOCK', false),
    ],

    'analytics' => [
        'base_url' => env('ANALYTICS_BASE_URL', 'http://127.0.0.1:8080'),
        'api_key' => env('ANALYTICS_API_KEY'),
    ],

];
