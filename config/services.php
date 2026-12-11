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

    'simpeg' => [
        'url' => env('SIMPEG_API_URL'),
        'key' => env('SIMPEG_API_KEY'),
    ],

    'simpeg_lite' => [
        'enabled' => filter_var(env('SIMPEG_LITE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('SIMPEG_BASE_URL', 'https://simpeg.bulelengkab.go.id/index.php/api_lite'), '/'),
        'client_id' => (string) env('SIMPEG_CLIENT_ID', ''),
        'client_secret' => (string) env('SIMPEG_CLIENT_SECRET', ''),
        'connect_timeout' => (int) env('SIMPEG_CONNECT_TIMEOUT', 15),
        'timeout' => (int) env('SIMPEG_TIMEOUT', 20),
        'verify_ssl' => filter_var(env('SIMPEG_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'force_ipv4' => filter_var(env('SIMPEG_FORCE_IPV4', true), FILTER_VALIDATE_BOOLEAN),
        'resolve_ip' => (string) env('SIMPEG_RESOLVE_IP', ''),
    ],

    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY', '6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY', '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe'),
    ],

    'sso' => [
        'enabled' => filter_var(env('SSO_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'issuer' => rtrim((string) env('SSO_ISSUER', 'https://sso.bllkom.site/kc/realms/Buleleng'), '/'),
        'portal_url' => rtrim((string) env('SSO_PORTAL_URL', 'https://sso.bllkom.site'), '/'),
        'client_id' => (string) env('SSO_CLIENT_ID', ''),
        'client_secret' => (string) env('SSO_CLIENT_SECRET', ''),
        'redirect_uri' => (string) env('SSO_REDIRECT_URI', 'http://localhost:5173/sso/callback'),
        'scopes' => (string) env('SSO_SCOPES', 'openid profile email'),
        'verify_ssl' => filter_var(env('SSO_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'auto_provision' => filter_var(env('SSO_AUTO_PROVISION', true), FILTER_VALIDATE_BOOLEAN),
    ],

];
