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
    // Legacy: используется только DeepSeekAnswerGrader, который оставлен
    // на переходный период. Актуальная конфигурация — config/ai.php.
    'deepseek' => [
        'api_key' => env('DEEPSEEK_API_KEY'),
        'base_url' => env('DEEPSEEK_API_URL', 'https://api.deepseek.com'),
        'model' => env('DEEPSEEK_VISION_MODEL', 'deepseek-v4-flash-vision-exp'),
        // Модель reasoning-типа: на размышления тратится больше токенов, чем
        // на сам JSON-ответ. При маленьком лимите ответ приходит пустым
        // (finish_reason=length, content=null) — нужен запас.
        'max_tokens' => env('DEEPSEEK_MAX_TOKENS', 2048),
        'timeout' => env('DEEPSEEK_TIMEOUT', 120),
    ],
];
