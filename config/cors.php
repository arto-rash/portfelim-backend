<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Token-based auth (Bearer), so we don't need cookies/credentials.
    // Lock this down to your real frontend origin in production.
    'allowed_origins' => array_filter(explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    // Cache the CORS preflight for 24h so the browser stops sending an OPTIONS
    // request before every API call (a non-simple cross-origin request is always
    // preflighted once; this removes the repeats).
    'max_age' => 86400,

    'supports_credentials' => false,

];
