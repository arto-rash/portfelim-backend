<?php

/*
| Labels for the teaching taxonomy in config/teaching.php. Slugs there are
| canonical; these are what a human reads. Served by GET /api/public/taxonomy.
*/

return [

    'subjects' => [
        'riyaziyyat' => 'Riyaziyyat',
        'fizika' => 'Fizika',
        'kimya' => 'Kimya',
        'biologiya' => 'Biologiya',
        'informatika' => 'İnformatika',
        'azerbaycan-dili' => 'Azərbaycan dili',
        'ingilis-dili' => 'İngilis dili',
        'rus-dili' => 'Rus dili',
        'turk-dili' => 'Türk dili',
        'alman-dili' => 'Alman dili',
        'fransiz-dili' => 'Fransız dili',
        'ereb-dili' => 'Ərəb dili',
        'tarix' => 'Tarix',
        'cografiya' => 'Coğrafiya',
        'edebiyyat' => 'Ədəbiyyat',
        'mentiq' => 'Məntiq',
        'musiqi' => 'Musiqi',
        'resm' => 'Rəsm',
        'ibtidai-sinifler' => 'İbtidai siniflər',
        'imtahana-hazirliq' => 'İmtahana hazırlıq',
    ],

    // Azerbaijani ordinals follow vowel harmony, so these are written out
    // rather than built from a suffix.
    'programs' => [
        'mektebe-hazirliq' => 'Məktəbə hazırlıq',
        'liseye-qebul' => 'Lisey və gimnaziyalara qəbul',
        'buraxilis-9' => 'Buraxılış imtahanı (9-cu sinif)',
        'buraxilis-11' => 'Buraxılış imtahanı (11-ci sinif)',
        'ali-mektebe-qebul' => 'Ali məktəbə qəbul',
        'kollece-qebul' => 'Kollecə qəbul',
        'magistratura' => 'Magistraturaya qəbul',
        'doktorantura' => 'Doktoranturaya qəbul',
        'rezidentura' => 'Rezidenturaya qəbul',
        'qabiliyyet' => 'Qabiliyyət imtahanları',
        'miq' => 'MİQ (müəllimlərin işə qəbulu)',
        'sertifikatlasdirma' => 'Müəllim sertifikatlaşdırması',
        'dovlet-qullugu' => 'Dövlət qulluğuna qəbul',
        'ielts' => 'IELTS',
        'toefl' => 'TOEFL',
        'sat' => 'SAT',
        'gre' => 'GRE',
        'olimpiada' => 'Olimpiada hazırlığı',
    ],

    'program_groups' => [
        'mekteb' => 'Məktəb',
        'qebul' => 'Qəbul',
        'muellimlik' => 'Müəllimlik',
        'karyera' => 'Dövlət və karyera',
        'beynelxalq' => 'Beynəlxalq imtahanlar',
        'olimpiada' => 'Olimpiada',
    ],

    'grades' => [
        'mektebeqeder' => 'Məktəbəqədər',
        '1' => '1-ci sinif',
        '2' => '2-ci sinif',
        '3' => '3-cü sinif',
        '4' => '4-cü sinif',
        '5' => '5-ci sinif',
        '6' => '6-cı sinif',
        '7' => '7-ci sinif',
        '8' => '8-ci sinif',
        '9' => '9-cu sinif',
        '10' => '10-cu sinif',
        '11' => '11-ci sinif',
        'universitet' => 'Universitet və böyüklər',
    ],

    'modes' => [
        'online' => 'Onlayn',
        // Not "evində" — bu, studiya, mərkəz və ya ofis də ola bilər.
        'teacher_place' => 'Müəllimin yanında',
        'student_place' => 'Şagirdin evində',
    ],

    'cities' => [
        'baki' => 'Bakı',
        'gence' => 'Gəncə',
        'sumqayit' => 'Sumqayıt',
        'mingecevir' => 'Mingəçevir',
        'sirvan' => 'Şirvan',
        'naxcivan' => 'Naxçıvan',
        'lenkeran' => 'Lənkəran',
        'seki' => 'Şəki',
        'yevlax' => 'Yevlax',
        'xankendi' => 'Xankəndi',
        'quba' => 'Quba',
        'qebele' => 'Qəbələ',
        'zaqatala' => 'Zaqatala',
        'agdam' => 'Ağdam',
        'berde' => 'Bərdə',
        'salyan' => 'Salyan',
        'xacmaz' => 'Xaçmaz',
        'masalli' => 'Masallı',
        'astara' => 'Astara',
        'imisli' => 'İmişli',
        'sabirabad' => 'Sabirabad',
        'goycay' => 'Göyçay',
        'tovuz' => 'Tovuz',
        'qazax' => 'Qazax',
        'agdas' => 'Ağdaş',
    ],

    'districts' => [
        'binaqadi' => 'Binəqədi',
        'qaradag' => 'Qaradağ',
        'xetai' => 'Xətai',
        'xezer' => 'Xəzər',
        'nesimi' => 'Nəsimi',
        'nizami' => 'Nizami',
        'narimanov' => 'Nərimanov',
        'pirallahi' => 'Pirallahı',
        'sabuncu' => 'Sabunçu',
        'sebail' => 'Səbail',
        'suraxani' => 'Suraxanı',
        'yasamal' => 'Yasamal',
    ],
    'languages' => [
        'azerbaycan' => 'Azərbaycan dili',
        'rus' => 'Rus dili',
        'ingilis' => 'İngilis dili',
        'turk' => 'Türk dili',
    ],

    'dayparts' => [
        'seher' => 'Səhər',
        'gunorta' => 'Günorta',
        'axsam' => 'Axşam',
    ],
];
