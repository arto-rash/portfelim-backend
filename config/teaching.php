<?php

/*
|--------------------------------------------------------------------------
| Teaching taxonomy — the public teacher directory's vocabulary
|--------------------------------------------------------------------------
|
| Slugs here are the canonical stored values AND the public URL segments
| (/teachers/riyaziyyat/baki), so they are deliberately Azerbaijani and
| deliberately hand-written rather than derived: Str::slug() mangles ə/ı/ç/ş
| and a generated slug could silently change under a library update, breaking
| indexed URLs.
|
| Human labels do NOT live here — they are translated in lang/{az,en,ru}/
| teaching.php and served already-localised by GET /api/public/taxonomy, so
| there is one source of truth for both frontends.
|
| Do not reuse config/curriculum.php's `core_subjects` for this: that list is
| five subjects scoped to AI textbook grounding and has no languages, history
| or geography.
*/

return [

    /*
    | Subjects a teacher can list. Order is display order in filters.
    */
    'subjects' => [
        'riyaziyyat',
        'fizika',
        'kimya',
        'biologiya',
        'informatika',
        'data-analitika',
        'azerbaycan-dili',
        'ingilis-dili',
        'rus-dili',
        'turk-dili',
        'alman-dili',
        'fransiz-dili',
        'ereb-dili',
        'tarix',
        'cografiya',
        'edebiyyat',
        'mentiq',
        'musiqi',
        'resm',
        'ibtidai-sinifler',
        'imtahana-hazirliq',
    ],

    /*
    | Who a teacher takes, from before school to adults. Stored as strings so
    | 'mektebeqeder' and 'universitet' sit in the same column as '9'.
    |
    | The key is still `grades` because it is the stored column and the public
    | URL segment, and renaming those would break indexed links for no gain.
    | The labels are what people read, and they say "level" rather than "class"
    | — this list stopped being only school years the moment preschool joined
    | it.
    */
    'grades' => ['mektebeqeder', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', 'universitet'],

    /*
    | The language a teacher actually teaches IN — the medium of instruction,
    | not a subject. A maths teacher who can run the lesson in Russian picks
    | 'rus' here; that is a different claim from teaching 'rus-dili' as a
    | subject, so the two vocabularies stay separate on purpose.
    */
    'languages' => ['azerbaycan', 'rus', 'ingilis', 'turk'],

    /*
    | Preparation programs — the goal a student is working toward, DİM-anchored
    | where DİM owns the exam. One curated facet that COMPOSES with the subject
    | filter: "MİQ riyaziyyat müəllimi" is program:miq + subject:riyaziyyat, so
    | subjects are never encoded into program names. Groups exist for display
    | order only; the program slug is the filterable unit. Optional on a
    | profile — a plain school-subject tutor legitimately has none.
    |
    | Adding a program later = one slug here + three labels in
    | lang/xx/teaching.php. Kept deliberately lean at launch: an empty facet
    | page reads as a dead marketplace.
    */
    'program_groups' => [
        'mekteb' => ['mektebe-hazirliq', 'liseye-qebul', 'buraxilis-9', 'buraxilis-11'],
        'qebul' => ['ali-mektebe-qebul', 'kollece-qebul', 'magistratura', 'doktorantura', 'rezidentura', 'qabiliyyet'],
        'muellimlik' => ['miq', 'sertifikatlasdirma'],
        'karyera' => ['dovlet-qullugu'],
        'beynelxalq' => ['ielts', 'toefl', 'sat', 'gre'],
        'olimpiada' => ['olimpiada'],
    ],

    /*
    | Rough availability. Deliberately three coarse buckets rather than a
    | timetable: a teacher will keep three checkboxes honest, and nobody
    | maintains a weekly grid on a directory listing. Exact times are settled
    | in the conversation the directory exists to start.
    */
    'dayparts' => ['seher', 'gunorta', 'axsam'],

    /*
    | Where lessons happen. `teacher_place` is intentionally NOT "the teacher's
    | home" — it may be a studio, centre or office, and the labels say so.
    */
    'modes' => ['online', 'teacher_place', 'student_place'],

    /*
    | Modes that require the teacher to have set a city (online does not).
    */
    'in_person_modes' => ['teacher_place', 'student_place'],

    /*
    | Cities and rayon centres. Not exhaustive for all 60+ rayons — these are
    | the ones with enough population to plausibly hold a tutoring market.
    */
    'cities' => [
        // The three largest first; then every city and district centre in
        // Azerbaijani alphabetical order.
        'baki',
        'gence',
        'sumqayit',
        'abseron',
        'agcabedi',
        'agdam',
        'agdas',
        'agstafa',
        'agsu',
        'astara',
        'babek',
        'balaken',
        'beyleqan',
        'berde',
        'bilesuvar',
        'cebrayil',
        'celilabad',
        'culfa',
        'daskesen',
        'fuzuli',
        'gedebey',
        'goranboy',
        'goycay',
        'goygol',
        'haciqabul',
        'xacmaz',
        'xankendi',
        'xizi',
        'xocali',
        'xocavend',
        'imisli',
        'ismayilli',
        'kelbecer',
        'kengerli',
        'kurdemir',
        'qax',
        'qazax',
        'qebele',
        'qobustan',
        'quba',
        'qubadli',
        'qusar',
        'lacin',
        'lerik',
        'lenkeran',
        'masalli',
        'mingecevir',
        'naftalan',
        'naxcivan',
        'neftcala',
        'oguz',
        'ordubad',
        'saatli',
        'sabirabad',
        'salyan',
        'samux',
        'sederek',
        'siyezen',
        'sabran',
        'sahbuz',
        'samaxi',
        'seki',
        'semkir',
        'serur',
        'sirvan',
        'susa',
        'terter',
        'tovuz',
        'ucar',
        'yardimli',
        'yevlax',
        'zaqatala',
        'zengilan',
        'zerdab',
    ],

    /*
    | Baku's 12 administrative rayons. Only offered when city = baki, because
    | "somewhere in Baku" is not a useful filter for a teacher who travels.
    */
    'districts' => [
        'baki' => [
            'binaqadi',
            'qaradag',
            'xetai',
            'xezer',
            'nesimi',
            'nizami',
            'narimanov',
            'pirallahi',
            'sabuncu',
            'sebail',
            'suraxani',
            'yasamal',
        ],
    ],

    /*
    | Free-text -> slug map used ONCE, by the migration that moves the old
    | `subjects` JSON array and `location` string onto the new pivot tables and
    | `city` column. Keys are compared lower-cased and trimmed. Anything that
    | doesn't match is dropped rather than guessed at.
    */
    'legacy_subject_map' => [
        'math' => 'riyaziyyat',
        'maths' => 'riyaziyyat',
        'mathematics' => 'riyaziyyat',
        'riyaziyyat' => 'riyaziyyat',
        'математика' => 'riyaziyyat',
        'physics' => 'fizika',
        'fizika' => 'fizika',
        'физика' => 'fizika',
        'chemistry' => 'kimya',
        'kimya' => 'kimya',
        'химия' => 'kimya',
        'biology' => 'biologiya',
        'biologiya' => 'biologiya',
        'биология' => 'biologiya',
        'informatics' => 'informatika',
        'informatika' => 'informatika',
        'computer science' => 'informatika',
        'информатика' => 'informatika',
        'azerbaijani' => 'azerbaycan-dili',
        'azerbaijani language' => 'azerbaycan-dili',
        'azərbaycan dili' => 'azerbaycan-dili',
        'азербайджанский язык' => 'azerbaycan-dili',
        'english' => 'ingilis-dili',
        'ingilis dili' => 'ingilis-dili',
        'английский язык' => 'ingilis-dili',
        'russian' => 'rus-dili',
        'rus dili' => 'rus-dili',
        'русский язык' => 'rus-dili',
        'turkish' => 'turk-dili',
        'türk dili' => 'turk-dili',
        'german' => 'alman-dili',
        'alman dili' => 'alman-dili',
        'french' => 'fransiz-dili',
        'fransız dili' => 'fransiz-dili',
        'arabic' => 'ereb-dili',
        'ərəb dili' => 'ereb-dili',
        'history' => 'tarix',
        'tarix' => 'tarix',
        'история' => 'tarix',
        'geography' => 'cografiya',
        'coğrafiya' => 'cografiya',
        'география' => 'cografiya',
        'literature' => 'edebiyyat',
        'ədəbiyyat' => 'edebiyyat',
        'литература' => 'edebiyyat',
        'logic' => 'mentiq',
        'məntiq' => 'mentiq',
        'логика' => 'mentiq',
        'music' => 'musiqi',
        'musiqi' => 'musiqi',
        'art' => 'resm',
        'rəsm' => 'resm',
    ],

    /*
    | Same idea for the old free-text `location`. Matched as a substring, so
    | "Bakı, Azərbaycan" and "Baku" both land on `baki`.
    */
    'legacy_city_map' => [
        'bakı' => 'baki',
        'baki' => 'baki',
        'baku' => 'baki',
        'баку' => 'baki',
        'gəncə' => 'gence',
        'gence' => 'gence',
        'ganja' => 'gence',
        'гянджа' => 'gence',
        'sumqayıt' => 'sumqayit',
        'sumqayit' => 'sumqayit',
        'sumgait' => 'sumqayit',
        'сумгаит' => 'sumqayit',
        'mingəçevir' => 'mingecevir',
        'mingachevir' => 'mingecevir',
        'naxçıvan' => 'naxcivan',
        'nakhchivan' => 'naxcivan',
        'lənkəran' => 'lenkeran',
        'lankaran' => 'lenkeran',
        'şəki' => 'seki',
        'sheki' => 'seki',
    ],
];
