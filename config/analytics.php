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
    | The team's own accounts that are not admins (second accounts, test
    | teachers). Comma-separated user ids. Together with the admins they are
    | the "team": dropped at ingest when signed in, and their browsers are
    | marked so the landing site (which has no login) skips them too.
    */

    'team_user_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('ANALYTICS_TEAM_USER_IDS', '')),
    ))),

    /*
    | The day the numbers became trustworthy (Y-m-d, Baku). Before it the
    | ingest secret was missing, so visitors were identified by Vercel's
    | egress address and no location was recorded; the admin report says so
    | for ranges that reach back past this date.
    */

    'accurate_since' => env('ANALYTICS_ACCURATE_SINCE'),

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
