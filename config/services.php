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

    'openrouter' => [
        'key' => env('OPENROUTER_API_KEY'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        'model' => env('OPENROUTER_MODEL', 'google/gemini-2.5-flash'),
        // PDF parsing engine: 'native' (model reads the PDF itself — free for Gemini/Claude,
        // billed only as input tokens), 'cloudflare-ai' (free OCR), or 'mistral-ocr'
        // ($2/1k pages, best for scanned/handwritten PDFs).
        'pdf_engine' => env('OPENROUTER_PDF_ENGINE', 'native'),
        // Optional hard override for output tokens. Leave empty to auto-size to the
        // number of questions (recommended). Lower = smaller required credit reserve.
        'max_tokens' => env('OPENROUTER_MAX_TOKENS'),
        // Sent as headers for OpenRouter rankings (optional but recommended).
        'site_url' => env('OPENROUTER_SITE_URL', env('APP_URL')),
        'app_name' => env('OPENROUTER_APP_NAME', env('APP_NAME', 'FaridaAI')),
        'timeout' => (int) env('OPENROUTER_TIMEOUT', 240),
    ],

];
