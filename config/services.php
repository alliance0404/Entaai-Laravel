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

    'ai_builder' => [
        'url' => env('AI_BUILDER_URL', 'http://localhost:8000'),
        'fallback_url' => env('AI_BUILDER_FALLBACK_URL'),
        'integration_base' => env('AI_BUILDER_INTEGRATION_BASE', env('APP_URL').'/api'),
    ],

    'vmodel' => [
        'api_base' => env('VMODEL_API_BASE', 'https://api.vmodel.ai'),
        'talking_model' => env('VMODEL_TALKING_MODEL', 'talking-photo-turbo'),
        'talking_models' => [
            'talking-photo-turbo' => env('VMODEL_TALKING_TURBO_VERSION', '11fee5368eda61d569f53f1b24ce1c53b06c867157cd833e9a0a97b66096f974'),
            'talking-photo-sonic' => env('VMODEL_TALKING_SONIC_VERSION', 'c6d80220ce71d8df04d5dbf2b189b70b9f4937aea6a030de12cb46951b24d134'),
        ],
        'talking_version' => env('VMODEL_TALKING_VERSION', '11fee5368eda61d569f53f1b24ce1c53b06c867157cd833e9a0a97b66096f974'),
        'default_speech_url' => env('VMODEL_DEFAULT_SPEECH_URL'),
    ],

    'google' => [
        'service_account_json' => env('GOOGLE_SERVICE_ACCOUNT_JSON'),
        'service_account_path' => env('GOOGLE_SERVICE_ACCOUNT_PATH'),
        'impersonate' => env('GOOGLE_IMPERSONATE_EMAIL'),
        'scopes' => env('GOOGLE_SCOPES'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'image_model' => env('GEMINI_IMAGE_MODEL', 'gemini-2.5-flash-image'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => env('GEMINI_TIMEOUT', 45),
    ],

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'redirect' => env('META_REDIRECT_URI', env('APP_URL').'/api/integrations/meta/callback'),
        'verify_token' => env('META_VERIFY_TOKEN'),
        'version' => env('META_API_VERSION', 'v20.0'),
    ],

    'telegram' => [
        'webhook_url' => env('TELEGRAM_WEBHOOK_URL'),
    ],

    'sendgrid' => [
        'api_key' => env('SENDGRID_API_KEY', env('MAIL_PASSWORD')),
        'from' => env('SENDGRID_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
    ],

];
