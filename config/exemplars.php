<?php

return [
    // Style exemplars: real Azerbaijani exam questions injected into the prompt as
    // phrasing/difficulty/format references (the model is told to write NEW ones,
    // never copy). Off switch + how many to attach per generation.
    'enabled' => env('EXEMPLARS_ENABLED', true),
    'max' => 3,

    // Total chars of exemplar text injected into a prompt (kept small — style, not content).
    'context_char_cap' => 4000,

    // Public dataset: hajili/az-college-questions (native AZ school/college questions).
    'sources' => [
        'az-college-questions' => [
            'mc' => 'https://huggingface.co/datasets/hajili/az-college-questions/resolve/main/mc_questions.csv',
            'open' => 'https://huggingface.co/datasets/hajili/az-college-questions/resolve/main/open_questions.csv',
        ],
    ],

    // Map a form subject label (any locale) to a canonical exemplar key. Matched
    // case-insensitively; the form's subj_* key is accepted too.
    'subject_map' => [
        'mathematics' => 'math', 'riyaziyyat' => 'math', 'математика' => 'math', 'subj_math' => 'math',
        'azerbaijani language' => 'azlang', 'azərbaycan dili' => 'azlang', 'азербайджанский язык' => 'azlang', 'subj_azlang' => 'azlang',
        'literature' => 'azlit', 'ədəbiyyat' => 'azlit', 'литература' => 'azlit', 'subj_azlit' => 'azlit',
        'english' => 'english', 'ingilis dili' => 'english', 'английский язык' => 'english', 'subj_english' => 'english',
        'russian' => 'russian', 'rus dili' => 'russian', 'русский язык' => 'russian', 'subj_russian' => 'russian',
        'physics' => 'physics', 'fizika' => 'physics', 'физика' => 'physics', 'subj_physics' => 'physics',
        'chemistry' => 'chemistry', 'kimya' => 'chemistry', 'химия' => 'chemistry', 'subj_chemistry' => 'chemistry',
        'biology' => 'biology', 'biologiya' => 'biology', 'биология' => 'biology', 'subj_biology' => 'biology',
        'history' => 'history', 'tarix' => 'history', 'история' => 'history', 'subj_history' => 'history',
        'geography' => 'geography', 'coğrafiya' => 'geography', 'география' => 'geography', 'subj_geography' => 'geography',
        'informatics' => 'informatics', 'informatika' => 'informatics', 'информатика' => 'informatics', 'subj_informatics' => 'informatics',
        'science' => 'science', 'təbiət elmləri' => 'science', 'естествознание' => 'science', 'subj_science' => 'science',
    ],

    // Best-effort ingest-time subject classifier over the dataset's chapter/source
    // text (it has no subject column). First matching key wins, so the order is
    // deliberate: distinctive subjects first, ambiguous roots ("kök") resolved by
    // putting math before biology. Unmatched rows are stored with a null key and
    // are still reachable by topic similarity.
    'classifier' => [
        'english' => ['english', 'ingilis', 'elementary', 'intermediate', 'advanced level', 'dialogue', 'grammar', 'vocabulary'],
        'russian' => ['русск', 'rus dili'],
        'informatics' => ['informatika', 'alqoritm', 'proqram', 'kompüter', 'say sistem', 'verilənlər bazası'],
        'azlit' => ['ədəbiyyat', 'oxu nümunə', 'sinifdənxaric oxu', 'hikmət', 'həyat lövhələri', 'poema', 'şeir'],
        'azlang' => ['cümlə', 'nitq hiss', 'söz birləş', 'üslubiyyat', 'orfoqrafiya', 'fonetika', 'morfologiya', 'sintaksis', 'sifət', 'isim', 'fel', 'saitlər', 'samitlər'],
        'geography' => ['coğrafiya', 'atmosfer', 'hidrosfer', 'litosfer', 'relyef', 'iqlim', 'yer qabığı', 'yerin təbəqələri', 'yerin hava', 'okean', 'materik', 'yer təbiəti'],
        'history' => ['xanlıq', 'cümhuriyyət', 'imperiya', 'sasani', 'xilafət', 'səfəvi', 'atropaten', 'albaniya', 'orta əsr', 'əsrin', ' əsr', 'əsrlər', 'milli-azadlıq', 'sovet', 'qədim azərbaycan', 'dövlətləri', 'müharibə', 'işğal', 'manna', 'qacar', 'illərdə', 'mədəni quruculuq', 'qəhrəmanlıq'],
        'chemistry' => ['kimya', 'reaksiya', 'turş', 'oksid', 'valentlik', 'qələvi', 'oksigen', 'hidrogen', 'kation', 'anion', 'aqreqat halı'],
        'physics' => ['hərəkət', 'qüvvə', 'təcil', 'sürət', 'dinamika', 'elektrik', 'təzyiq', 'istilik', 'saxlanma qanunları', 'mexanika', 'maqnit', 'optik', 'rəqs', 'dalğa', 'kondensator', 'cərəyan'],
        'math' => ['riyaziyyat', 'kəsr', 'triqonometr', 'funksiya', 'törəmə', 'ardıcıllıq', 'tənlik', 'kvadrat', 'loqarifm', 'üstlü', 'ədəd', 'həndəs', 'çoxbucaqlı', 'faiz', 'kombinator', 'ehtimal', 'inteqral', 'limit'],
        'biology' => ['zoologiya', 'bitki', 'hüceyrə', 'orqanizm', 'kök', 'zoğ', 'yarpaq', 'gövdə', 'çoxalma', 'çiçəkli', 'toxumlu', 'göbələk', 'bakteriya', 'onurğalı', 'onurğasız', 'botanika'],
        'science' => ['təbiət elmləri', 'təbiətşünaslıq'],
    ],
];
