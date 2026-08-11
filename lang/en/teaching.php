<?php

/*
| Labels for the teaching taxonomy in config/teaching.php. Slugs there are
| canonical; these are what a human reads. Served by GET /api/public/taxonomy.
*/

return [

    'subjects' => [
        'riyaziyyat' => 'Mathematics',
        'fizika' => 'Physics',
        'kimya' => 'Chemistry',
        'biologiya' => 'Biology',
        'informatika' => 'Informatics',
        'azerbaycan-dili' => 'Azerbaijani',
        'ingilis-dili' => 'English',
        'rus-dili' => 'Russian',
        'turk-dili' => 'Turkish',
        'alman-dili' => 'German',
        'fransiz-dili' => 'French',
        'ereb-dili' => 'Arabic',
        'tarix' => 'History',
        'cografiya' => 'Geography',
        'edebiyyat' => 'Literature',
        'mentiq' => 'Logic',
        'musiqi' => 'Music',
        'resm' => 'Art',
        'ibtidai-sinifler' => 'Primary school',
        'imtahana-hazirliq' => 'Exam preparation',
    ],

    'grades' => [
        'mektebeqeder' => 'Preschool',
        '1' => 'Grade 1',
        '2' => 'Grade 2',
        '3' => 'Grade 3',
        '4' => 'Grade 4',
        '5' => 'Grade 5',
        '6' => 'Grade 6',
        '7' => 'Grade 7',
        '8' => 'Grade 8',
        '9' => 'Grade 9',
        '10' => 'Grade 10',
        '11' => 'Grade 11',
        'universitet' => 'University and adults',
    ],

    'modes' => [
        'online' => 'Online',
        // Not "at the teacher's home" — it may be a studio, centre or office.
        'teacher_place' => "At the teacher's place",
        'student_place' => "At the student's home",
    ],

    'cities' => [
        'baki' => 'Baku',
        'gence' => 'Ganja',
        'sumqayit' => 'Sumqayit',
        'mingecevir' => 'Mingachevir',
        'sirvan' => 'Shirvan',
        'naxcivan' => 'Nakhchivan',
        'lenkeran' => 'Lankaran',
        'seki' => 'Shaki',
        'yevlax' => 'Yevlakh',
        'xankendi' => 'Khankendi',
        'quba' => 'Quba',
        'qebele' => 'Gabala',
        'zaqatala' => 'Zaqatala',
        'agdam' => 'Aghdam',
        'berde' => 'Barda',
        'salyan' => 'Salyan',
        'xacmaz' => 'Khachmaz',
        'masalli' => 'Masally',
        'astara' => 'Astara',
        'imisli' => 'Imishli',
        'sabirabad' => 'Sabirabad',
        'goycay' => 'Goychay',
        'tovuz' => 'Tovuz',
        'qazax' => 'Qazakh',
        'agdas' => 'Aghdash',
    ],

    'districts' => [
        'binaqadi' => 'Binagadi',
        'qaradag' => 'Garadagh',
        'xetai' => 'Khatai',
        'xezer' => 'Khazar',
        'nesimi' => 'Nasimi',
        'nizami' => 'Nizami',
        'narimanov' => 'Narimanov',
        'pirallahi' => 'Pirallahi',
        'sabuncu' => 'Sabunchu',
        'sebail' => 'Sabail',
        'suraxani' => 'Surakhani',
        'yasamal' => 'Yasamal',
    ],
    'languages' => [
        'azerbaycan' => 'Azerbaijani',
        'rus' => 'Russian',
        'ingilis' => 'English',
        'turk' => 'Turkish',
    ],

    'dayparts' => [
        'seher' => 'Morning',
        'gunorta' => 'Afternoon',
        'axsam' => 'Evening',
    ],
];
