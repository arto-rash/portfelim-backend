<?php

return [
    // Official e-textbook portal (national curriculum textbooks as EPUB).
    'source' => 'Azerbaijani national curriculum',
    'base_url' => env('CURRICULUM_BASE_URL', 'https://e-derslik.edu.az'),

    // Subjects we ingest + ground on first. Order is display order.
    'core_subjects' => ['math', 'physics', 'chemistry', 'biology', 'informatics'],

    // Map the raw textbook / form subject label to a canonical key. Keys are
    // matched case-insensitively; the form's `subject_key` (subj_*) also maps.
    'subject_map' => [
        // math
        'riyaziyyat' => 'math', 'mathematics' => 'math', 'математика' => 'math', 'subj_math' => 'math',
        // physics
        'fizika' => 'physics', 'physics' => 'physics', 'физика' => 'physics', 'subj_physics' => 'physics',
        // chemistry
        'kimya' => 'chemistry', 'chemistry' => 'chemistry', 'химия' => 'chemistry', 'subj_chemistry' => 'chemistry',
        // biology
        'biologiya' => 'biology', 'biology' => 'biology', 'биология' => 'biology', 'subj_biology' => 'biology',
        // informatics
        'informatika' => 'informatics', 'informatics' => 'informatics', 'информатика' => 'informatics', 'subj_informatics' => 'informatics',
    ],

    // Human labels for the canonical keys (used in the AI prompt).
    'subject_labels' => [
        'math' => 'Mathematics',
        'physics' => 'Physics',
        'chemistry' => 'Chemistry',
        'biology' => 'Biology',
        'informatics' => 'Informatics',
    ],

    // Per-generation cap on injected chapter text (chars) so the prompt stays bounded.
    'context_char_cap' => 12000,
    'max_chapters' => 3,
];
