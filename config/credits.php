<?php

return [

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

];
