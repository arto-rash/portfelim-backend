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
        // Azerbaijani language (the native-language programme; in the Russian or
        // English sector CurriculumGrounding prefers 'azlang_state').
        'azərbaycan dili' => 'azlang', 'azerbaijani language' => 'azlang', 'азербайджанский язык' => 'azlang', 'subj_azlang' => 'azlang',
        // literature
        'ədəbiyyat' => 'azlit', 'literature' => 'azlit', 'литература' => 'azlit', 'subj_azlit' => 'azlit',
        // history: the form's "Tarix" is Azərbaycan tarixi; Ümumi tarix is its own book
        'tarix' => 'history_az', 'azərbaycan tarixi' => 'history_az', 'history' => 'history_az', 'история' => 'history_az',
        'история азербайджана' => 'history_az', 'subj_history' => 'history_az',
        'ümumi tarix' => 'history_world', 'world history' => 'history_world', 'всеобщая история' => 'history_world',
        // geography
        'coğrafiya' => 'geography', 'geography' => 'geography', 'география' => 'geography', 'subj_geography' => 'geography',
        // English (in the Russian sector the native Russian course is 'russian_native')
        'ingilis dili' => 'english', 'english' => 'english', 'английский язык' => 'english', 'subj_english' => 'english',
        'rus dili' => 'russian', 'russian' => 'russian', 'русский язык' => 'russian', 'subj_russian' => 'russian',
        // primary-school science
        'həyat bilgisi' => 'science', 'təbiət elmləri' => 'science', 'science' => 'science', 'естествознание' => 'science', 'subj_science' => 'science',
        // textbook titles the importer meets (e-derslik / trims.edu.az catalogs)
        'təbiət' => 'science', 'природа' => 'science', 'познание мира' => 'science',
        'happy campers' => 'english', 'английский' => 'english',
    ],

    // Textbook importer (curriculum:ingest). The importer classifies a catalog
    // title with subject_map above, then picks the sector key: the
    // state-language course ("dövlət dili", or a Cyrillic "Азербайджанский
    // язык" book) → azlang_state; Russian as the language of instruction
    // ("tədris dili", "язык обучения", Cyrillic e-derslik "Русский язык") →
    // russian_native, as a foreign language ("xarici dil") → russian; a
    // Cyrillic "Литература" book is the Russian sector's literature course
    // (its own programme, not a translation of Ədəbiyyat) → rulit.
    'trims_url' => env('CURRICULUM_TRIMS_URL', 'https://trims.edu.az'),
    'request_delay_ms' => (int) env('CURRICULUM_REQUEST_DELAY_MS', 700),

    // Scanned (image-only) pages: 'tesseract' (free, local), 'ai' (Gemini via
    // OpenRouterService::ocrPages, paid) or 'hybrid' – Tesseract first, and
    // only low-confidence or formula-heavy pages go to the AI.
    'ocr' => env('CURRICULUM_OCR', 'hybrid'),
    'ocr_tools' => [
        'tesseract' => env('TESSERACT_PATH', 'tesseract'),
        'pdftotext' => env('PDFTOTEXT_PATH', 'pdftotext'),
        'pdftoppm' => env('PDFTOPPM_PATH', 'pdftoppm'),
        'pdfinfo' => env('PDFINFO_PATH', 'pdfinfo'),
    ],
    'ocr_hybrid' => [
        // Mean word confidence (0–100) under which a page goes to the AI.
        'min_conf' => 60,
        // Stricter bar for math/physics/chemistry pages, where Tesseract
        // garbles fractions, powers and symbols even at decent confidence.
        'formula_subjects' => ['math', 'physics', 'chemistry'],
        'formula_min_conf' => 75,
        'formula_symbol_ratio' => 0.12, // math symbols+digits per letter
        'formula_equals' => 4,          // "=" signs on the page
        // Pages with less OCR text than this are pictures – never worth the AI.
        'min_text_chars' => 80,
    ],
    // Rough Gemini 2.5 Flash cost of one scanned page (≈1.5k image tokens
    // in, ≈0.8k text out) – for --dry-run estimates only.
    'ai_cost_per_page' => (float) env('CURRICULUM_AI_COST_PER_PAGE', 0.0025),
    'pdf_dpi' => 250,

    // Human labels for the canonical keys (used in the AI prompt).
    'subject_labels' => [
        'math' => 'Mathematics',
        'physics' => 'Physics',
        'chemistry' => 'Chemistry',
        'biology' => 'Biology',
        'informatics' => 'Informatics',
        'azlang' => 'Azerbaijani language',
        'azlang_state' => 'Azerbaijani as the state language',
        'azlit' => 'Literature',
        'rulit' => 'Literature (Russian sector)',
        'history_az' => 'History of Azerbaijan',
        'history_world' => 'World history',
        'geography' => 'Geography',
        'english' => 'English',
        'russian' => 'Russian language',
        'russian_native' => 'Russian language (native)',
        'science' => 'Science',
    ],

    // Per-generation cap on injected chapter text (chars) so the prompt stays bounded.
    'context_char_cap' => 12000,
    'max_chapters' => 3,

    // Lesson excerpts only when they are about the teacher's topic (pgvector
    // cosine distance): a chapter this close always counts; up to the loose
    // bound only when its title names the topic. Otherwise the topic list
    // goes alone and the topic is treated as revision.
    'semantic_close' => (float) env('CURRICULUM_SEMANTIC_CLOSE', 0.25),
    'semantic_loose' => (float) env('CURRICULUM_SEMANTIC_LOOSE', 0.5),
];
