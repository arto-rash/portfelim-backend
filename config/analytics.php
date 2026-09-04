<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ingest secret
    |--------------------------------------------------------------------------
    |
    | Page views arrive via each Next.js site's own /api/pulse route, which
    | forwards them here together with the visitor's IP and Vercel's geo
    | headers. Those forwarded values are only believed when the request
    | carries this secret in X-Analytics-Secret — otherwise every visitor
    | would be free to claim any address. Left empty, forwarded headers are
    | ignored and all traffic through Vercel collapses onto its egress IP.
    |
    */

    'secret' => (string) env('ANALYTICS_INGEST_SECRET', ''),

    /*
    |--------------------------------------------------------------------------
    | Reporting day
    |--------------------------------------------------------------------------
    |
    | The application runs in UTC; the people reading the reports live in
    | Baku. Every event is stamped with the calendar day in this zone at the
    | moment it arrives, so "yesterday" in the admin console means yesterday
    | for the admin, and the daily series never has to shift on read.
    |
    */

    'timezone' => env('ANALYTICS_TIMEZONE', 'Asia/Baku'),

    /*
    |--------------------------------------------------------------------------
    | Visitor identity
    |--------------------------------------------------------------------------
    |
    | Cookieless: a visitor is sha256(salt | site | ip | user agent). The salt
    | is random, stored per period and thrown away when the period ends, so
    | the hash cannot be reversed later even with the raw inputs. `monthly`
    | gives exact uniques per calendar month at the cost of a slight
    | overcount for ranges that cross a month boundary; `daily` is the
    | stricter Plausible-style option where uniques are exact per day only.
    |
    | A visit (session) ends after this many minutes without a new event.
    |
    */

    'salt_rotation' => env('ANALYTICS_SALT_ROTATION', 'monthly'),

    'session_minutes' => (int) env('ANALYTICS_SESSION_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Housekeeping
    |--------------------------------------------------------------------------
    |
    | Raw events older than the retention window are pruned nightly by
    | `analytics:prune` (scheduled in bootstrap/app.php). Admins' own
    | app.jabish.az traffic is dropped at ingest so the numbers describe the
    | audience, not the people running the site.
    |
    */

    'retention_days' => (int) env('ANALYTICS_RETENTION_DAYS', 730),

    'exclude_admins' => (bool) env('ANALYTICS_EXCLUDE_ADMINS', true),

    /*
    |--------------------------------------------------------------------------
    | Rate limit
    |--------------------------------------------------------------------------
    |
    | Per resolved client IP, per minute. A human clicking around produces a
    | handful of events a minute; this only exists to bound a script.
    |
    */

    'rate_per_minute' => (int) env('ANALYTICS_RATE_PER_MINUTE', 120),

    /*
    |--------------------------------------------------------------------------
    | Sites
    |--------------------------------------------------------------------------
    |
    | The two properties being measured and the hosts each answers on. A
    | referrer on one of a site's own hosts is internal navigation and is
    | not recorded, while a landing → app hop keeps "jabish.az" as its
    | referrer — the one internal referral worth seeing.
    |
    */

    'sites' => [
        'landing' => ['hosts' => ['jabish.az', 'www.jabish.az']],
        'app' => ['hosts' => ['app.jabish.az']],
    ],

];
