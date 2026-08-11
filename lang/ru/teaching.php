<?php

/*
| Labels for the teaching taxonomy in config/teaching.php. Slugs there are
| canonical; these are what a human reads. Served by GET /api/public/taxonomy.
*/

return [

    'subjects' => [
        'riyaziyyat' => 'Математика',
        'fizika' => 'Физика',
        'kimya' => 'Химия',
        'biologiya' => 'Биология',
        'informatika' => 'Информатика',
        'azerbaycan-dili' => 'Азербайджанский язык',
        'ingilis-dili' => 'Английский язык',
        'rus-dili' => 'Русский язык',
        'turk-dili' => 'Турецкий язык',
        'alman-dili' => 'Немецкий язык',
        'fransiz-dili' => 'Французский язык',
        'ereb-dili' => 'Арабский язык',
        'tarix' => 'История',
        'cografiya' => 'География',
        'edebiyyat' => 'Литература',
        'mentiq' => 'Логика',
        'musiqi' => 'Музыка',
        'resm' => 'Рисование',
        'ibtidai-sinifler' => 'Начальные классы',
        'imtahana-hazirliq' => 'Подготовка к экзаменам',
    ],

    'grades' => [
        'mektebeqeder' => 'Дошкольники',
        '1' => '1 класс',
        '2' => '2 класс',
        '3' => '3 класс',
        '4' => '4 класс',
        '5' => '5 класс',
        '6' => '6 класс',
        '7' => '7 класс',
        '8' => '8 класс',
        '9' => '9 класс',
        '10' => '10 класс',
        '11' => '11 класс',
        'universitet' => 'Университет и взрослые',
    ],

    'modes' => [
        'online' => 'Онлайн',
        // Не «дома у преподавателя» — это может быть студия, центр или офис.
        'teacher_place' => 'У преподавателя',
        'student_place' => 'У ученика дома',
    ],

    'cities' => [
        'baki' => 'Баку',
        'gence' => 'Гянджа',
        'sumqayit' => 'Сумгаит',
        'mingecevir' => 'Мингечевир',
        'sirvan' => 'Ширван',
        'naxcivan' => 'Нахчыван',
        'lenkeran' => 'Ленкорань',
        'seki' => 'Шеки',
        'yevlax' => 'Евлах',
        'xankendi' => 'Ханкенди',
        'quba' => 'Губа',
        'qebele' => 'Габала',
        'zaqatala' => 'Загатала',
        'agdam' => 'Агдам',
        'berde' => 'Барда',
        'salyan' => 'Сальян',
        'xacmaz' => 'Хачмаз',
        'masalli' => 'Масаллы',
        'astara' => 'Астара',
        'imisli' => 'Имишли',
        'sabirabad' => 'Сабирабад',
        'goycay' => 'Гёйчай',
        'tovuz' => 'Товуз',
        'qazax' => 'Казах',
        'agdas' => 'Агдаш',
    ],

    'districts' => [
        'binaqadi' => 'Бинагади',
        'qaradag' => 'Гарадаг',
        'xetai' => 'Хатаи',
        'xezer' => 'Хазар',
        'nesimi' => 'Насими',
        'nizami' => 'Низами',
        'narimanov' => 'Нариманов',
        'pirallahi' => 'Пираллахи',
        'sabuncu' => 'Сабунчу',
        'sebail' => 'Сабаил',
        'suraxani' => 'Сурахани',
        'yasamal' => 'Ясамал',
    ],
    'languages' => [
        'azerbaycan' => 'Азербайджанский',
        'rus' => 'Русский',
        'ingilis' => 'Английский',
        'turk' => 'Турецкий',
    ],

    'dayparts' => [
        'seher' => 'Утро',
        'gunorta' => 'День',
        'axsam' => 'Вечер',
    ],
];
