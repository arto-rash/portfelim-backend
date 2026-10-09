<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Free-usage period
    |--------------------------------------------------------------------------
    |
    | While true, generation is unmetered: nothing is checked, nothing is
    | charged, and the app hides the balance and the top-up entry points in
    | favour of a banner explaining why. The prices below stay exactly as they
    | are — set this to false and billing resumes at those prices, with every
    | balance and ledger entry intact.
    |
    | Kept as a flag rather than zeroed prices so the reason is readable in one
    | place instead of inferred from five variables that all happen to be 0.
    */

    'free' => (bool) env('CREDITS_FREE', true),

    /*
    |--------------------------------------------------------------------------
    | Credit cost per generated question
    |--------------------------------------------------------------------------
    |
    | The total cost of a generation is:
    |     max(min_cost, (num_mcq + num_open) * cost_per_question)
    |
    | Tune these as your real OpenRouter spend becomes clear.
    */

    'cost_per_question' => (int) env('CREDITS_COST_PER_QUESTION', 1),

    'min_cost' => (int) env('CREDITS_MIN_COST', 1),

    // Credits granted automatically to a teacher when they register.
    'signup_bonus' => (int) env('CREDITS_SIGNUP_BONUS', 20),

    // Hard caps to keep a single request (and its token cost) bounded.
    'max_questions_per_set' => (int) env('CREDITS_MAX_QUESTIONS', 50),

    // AI autograding of open questions: charged per graded submission, on
    // success only. If the teacher can't afford it, grading silently skips
    // (manual grading always remains available).
    'grading_cost_per_submission' => (int) env('CREDITS_GRADING_COST', 1),

    // AI class materials (lesson plan / worksheet / study notes) — flat cost
    // per generation, reserved up front and refunded on failure like exams.
    'material_cost' => (int) env('CREDITS_MATERIAL_COST', 3),

    /*
    |--------------------------------------------------------------------------
    | Credit packs (self-service purchase)
    |--------------------------------------------------------------------------
    |
    | A low-commitment entry price plus larger packs that reward buying more
    | via BONUS credits (feels generous, not "cheaper"). `credits` is the base
    | amount paid for; `bonus` is granted on top; the teacher receives
    | credits + bonus. Effective rate falls with size (0.10 -> 0.09 -> 0.067
    | AZN/credit) so bulk clearly wins without a scary sticker price.
    | There is no real payment step yet — grants are instant; a provider later
    | confirms `price_azn` before granting (see CreditController::purchase).
    */
    'packs' => [
        ['id' => 'starter', 'credits' => 10, 'bonus' => 0, 'price_azn' => 1],
        ['id' => 'teacher', 'credits' => 100, 'bonus' => 10, 'price_azn' => 10, 'popular' => true],
        ['id' => 'pro', 'credits' => 500, 'bonus' => 100, 'price_azn' => 40, 'best_value' => true],
    ],

    // Photo check: reading and grading a student's written test from photos,
    // per page photographed, charged when the reading succeeds.
    'photo_check_per_page' => (int) env('CREDITS_PHOTO_CHECK_PER_PAGE', 2),
];
