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

    // The user promoted to admin (can manage the shared/global resource library).
    'admin' => [
        'email' => env('ADMIN_EMAIL', 'rashid.artoghrul@gmail.com'),
        // Get a short mail for every new account (App\Models\User::booted).
        // Comma-separated; empty turns the notice off.
        'signup_notify_emails' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ADMIN_SIGNUP_NOTIFY_EMAIL', 'artoghrul@jabish.az')),
        ))),
    ],

    // Teacher premium placement (top of directory searches). Display price only
    // for now — activation is self-service until a payment provider is wired in.
    'premium' => [
        'price_azn' => env('PREMIUM_PRICE_AZN', 5),
    ],

    // A teacher's directory listing. Priced at 0 at launch, which is what makes
    // it genuinely free rather than "advertised then not charged" — the gate,
    // the window and the revenue row all exist, so wiring a provider is a
    // one-place change (see App\Services\ListingService). Set LISTING_PRICE_AZN
    // only once a real charge happens, or the UI starts lying.
    'listing' => [
        'price_azn' => env('LISTING_PRICE_AZN', 0),
        'months' => env('LISTING_MONTHS', 1),
    ],

    // Qurum (organization) plan. New qurums start on a free trial; after that
    // the admin activates the plan manually (payment seam — no provider yet).
    'org_plan' => [
        'price_azn' => env('ORG_PLAN_PRICE_AZN', 50),
        'trial_days' => env('ORG_PLAN_TRIAL_DAYS', 30),
    ],

    // External LaTeX -> image renderer used for $...$ equations in PDF/DOCX exports.
    // Sup/sub render offline; only full equations hit this. Swap for a self-hosted
    // renderer by setting MATH_RENDER_URL (must accept a url-encoded LaTeX suffix).
    'math' => [
        'render_url' => env('MATH_RENDER_URL', 'https://latex.codecogs.com/png.image?'),
        // Off: formulas export as their LaTeX text and nothing calls the
        // renderer (the test suite, or an outage you want to route around).
        'enabled' => (bool) env('MATH_RENDER_ENABLED', true),
    ],

    // Figures (graphs, solids) as PNGs for PDF and Word: the app's own
    // renderer (frontend app/api/figure), so paper matches the screen.
    // Empty url or secret: exports leave figures out, nothing is called.
    // Openverse picture search (FigurePictures): a registered key lifts the anonymous rate limit.
    'openverse' => [
        'client_id' => env('OPENVERSE_CLIENT_ID'),
        'client_secret' => env('OPENVERSE_CLIENT_SECRET'),
    ],

    // Picture search (FigurePictures): Google Images through serper.dev when
    // a key is set; without one, Openverse's openly licensed pictures.
    'serper' => [
        'key' => env('SERPER_API_KEY'),
    ],

    'figures' => [
        'render_url' => env('FIGURE_RENDER_URL'),
        'secret' => env('FIGURE_RENDER_SECRET'),
    ],

    'openrouter' => [
        'key' => env('OPENROUTER_API_KEY'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        // Writing tests, figures, materials and grading. Chosen 2026-11-19 over
        // Gemini 2.5 Flash (which Google redirects to a lite model on 1 Dec):
        // on 24 Azerbaijani test requests, no worse on keys, figures or language
        // and about a fifth of the price, with thinking kept low (exam_reasoning).
        'model' => env('OPENROUTER_MODEL', 'openai/gpt-6-luna'),
        // How hard the model thinks while writing a test. 'low' cut Luna's wait
        // from ~45 s to ~36 s at no loss; null leaves the model's own default.
        'exam_reasoning' => env('OPENROUTER_EXAM_REASONING', 'low'),
        // Answer-key recheck: it must know Azerbaijani school facts. On 140
        // TUMLU questions with 47 planted wrong keys, Gemini Flash-Lite caught 46
        // and Luna 37-40 at any thinking level, so the check stays on Gemini –
        // a different model family from the writer, which also helps.
        'check_model' => env('OPENROUTER_CHECK_MODEL', 'google/gemini-3.5-flash-lite'),
        // Asked instead whenever the chosen model errors, is rate-limited or is
        // down (OpenRouter's own fallback). Billed only when it actually answers.
        'fallback_model' => env('OPENROUTER_FALLBACK_MODEL', 'google/gemini-3.6-flash'),
        // Reading the new-exam page's one sentence into its fields: a small,
        // fast model – the call runs as the teacher types.
        'interpret_model' => env('OPENROUTER_INTERPRET_MODEL', 'google/gemini-2.5-flash-lite'),
        // Voice input when the Gemini key below is missing or Google fails.
        // 3.5 Flash-Lite translated Russian into Azerbaijani; 3.1 Flash-Lite was
        // the fastest of the accurate ones (2026-11-19).
        'transcribe_model' => env('OPENROUTER_TRANSCRIBE_MODEL', 'google/gemini-3.1-flash-lite'),
        'transcribe_live_model' => env('OPENROUTER_TRANSCRIBE_LIVE_MODEL', 'google/gemini-3.1-flash-lite'),
        // Photo check: reading students' handwriting. The everyday model, and a
        // stronger one asked again only when a page reads poorly.
        'vision_model' => env('OPENROUTER_VISION_MODEL', 'openai/gpt-6-luna'),
        'vision_strong_model' => env('OPENROUTER_VISION_STRONG_MODEL', 'google/gemini-3.8-flash'),
        // PDF parsing engine: 'native' (model reads the PDF itself — free for Gemini/Claude,
        // billed only as input tokens), 'cloudflare-ai' (free OCR), or 'mistral-ocr'
        // ($2/1k pages, best for scanned/handwritten PDFs).
        'pdf_engine' => env('OPENROUTER_PDF_ENGINE', 'native'),
        // Optional hard override for output tokens. Leave empty to auto-size to the
        // number of questions (recommended). Lower = smaller required credit reserve.
        'max_tokens' => env('OPENROUTER_MAX_TOKENS'),
        // Sent as headers for OpenRouter rankings (optional but recommended).
        'site_url' => env('OPENROUTER_SITE_URL', env('APP_URL')),
        'app_name' => env('OPENROUTER_APP_NAME', env('APP_NAME', 'Jabish')),
        'timeout' => (int) env('OPENROUTER_TIMEOUT', 240),
    ],

    // Google's own Gemini API, used for voice input: the calls go out on our own
    // quota, not OpenRouter's shared one (rate-limited several times in testing),
    // and are paid from the prepaid credit on the Google account.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'),
        'transcribe_model' => env('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.1-flash-lite'),
    ],

    // LocRet-small embedding sidecar (deploy/embed) for semantic curriculum
    // retrieval. Leave the URL empty to keep the lexical (trigram) matcher.
    'embed' => [
        'url' => env('EMBED_URL'),
        'timeout' => (int) env('EMBED_TIMEOUT', 30),
        'dim' => (int) env('EMBED_DIM', 384),
        // Azerbaijani spell correction (SymSpell) is served by the same sidecar.
        'spell' => env('EMBED_SPELL', true),
    ],

    // Answer-key check after generation: Python "what does this print"
    // questions are run (resources/python/run_snippet.py), the other closed
    // questions solved once more by the model without seeing the key.
    'answer_check' => [
        'enabled' => env('ANSWER_CHECK', true),
        'python' => env('ANSWER_CHECK_PYTHON', 'python3'),
    ],

    /*
    | Google Identity Services. Only the client id is needed: the browser gets
    | an ID token and the API verifies its signature against Google's public
    | keys, so there is no secret to keep and no OAuth callback to register.
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

];
