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

    /*
    | Figures in questions — graphs, 3D solids (App\Support\FigureSpec).
    | Off until it ships: the model is not asked for figures and the editor
    | shows no figure controls. Mirrors FEATURES.figures in the frontend.
    */

    'figures' => (bool) env('FEATURE_FIGURES', false),

];
