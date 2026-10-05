<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Founding teachers
    |--------------------------------------------------------------------------
    |
    | The Teachers' Day 2026 offer: the first `limit` teachers to publish a
    | profile never pay for the AI tools. A spot is claimed the moment a
    | profile first goes public and is kept for good, even if the profile is
    | later hidden. Admins never take a spot; `excluded_user_ids` covers the
    | team's other accounts (comma-separated ids).
    |
    */

    'limit' => (int) env('FOUNDING_LIMIT', 25),

    /** The public site, for links to a teacher's profile in the mails. */
    'site_url' => rtrim((string) env('SITE_URL', 'https://jabish.az'), '/'),

    'excluded_user_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('FOUNDING_EXCLUDED_USER_IDS', '')),
    ))),

];
