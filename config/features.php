<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dormant platform features
    |--------------------------------------------------------------------------
    |
    | Roles open for self-registration. The staff (qurum) and student flows
    | are BUILT and stay in the codebase, but are dormant during the AI-first
    | relaunch — add 'staff' / 'student' back here to re-enable them.
    | Mirrors the frontend flags in frontend/lib/features.ts.
    |
    */

    'registration_roles' => ['teacher'],

    /*
    | Premium placement purchase. The activate endpoint grants premium with no
    | real payment step, so while the storefront is hidden the endpoint must
    | refuse too — hiding a button is not a gate. Mirrors FEATURES.premium in
    | frontend/lib/features.ts; flip both together.
    */

    'premium' => (bool) env('FEATURE_PREMIUM', false),

];
