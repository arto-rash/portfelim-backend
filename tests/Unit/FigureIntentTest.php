<?php

namespace Tests\Unit;

use App\Support\FigureIntent;
use PHPUnit\Framework\TestCase;

class FigureIntentTest extends TestCase
{
    public function test_drawn_topics_get_a_kind_and_a_share(): void
    {
        $this->assertSame(['kind' => 'geometry', 'share' => 0.7], FigureIntent::for('Riyaziyyat', 'Üçbucağın sahəsi'));
        $this->assertSame('geometry', FigureIntent::for('Riyaziyyat', 'ucbucaq')['kind'], 'without the letters ü and ç');
        $this->assertSame('geometry', FigureIntent::for('Математика', 'Площадь треугольника')['kind']);
        $this->assertSame('geometry', FigureIntent::for('Math', 'Area of a triangle')['kind']);
        $this->assertSame('geometry', FigureIntent::for('', 'Pifaqor teoremi')['kind'], 'no subject: the words decide');
        $this->assertSame(['kind' => 'solids', 'share' => 0.6], FigureIntent::for('Riyaziyyat', 'Prizmanın həcmi'));
        $this->assertSame('solids', FigureIntent::for('Математика', 'Объём цилиндра')['kind']);
        $this->assertSame(['kind' => 'graphs', 'share' => 0.4], FigureIntent::for('Riyaziyyat', 'Kvadratik funksiya'));
        $this->assertSame('graphs', FigureIntent::for('Математика', 'График функции')['kind']);
        $this->assertSame(['kind' => 'physics', 'share' => 0.4, 'kinds' => ['physics']], FigureIntent::for('Fizika', 'Nyutonun qanunları'));
        $this->assertSame('physics', FigureIntent::for('Физика', 'Электрическая цепь')['kind']);
        $this->assertSame(['kind' => 'map', 'share' => 0.3], FigureIntent::for('Coğrafiya', 'Materiklər və okeanlar'));
    }

    public function test_statistics_topics_get_stats_figures_and_the_graphs_hint(): void
    {
        $this->assertSame(['kind' => 'statistics', 'share' => 0.5], FigureIntent::for('Riyaziyyat', 'Median və moda', null, 6));
        $this->assertSame('statistics', FigureIntent::for('Riyaziyyat', 'Qutu-qulp diaqramı')['kind']);
        $this->assertSame('statistics', FigureIntent::for('Riyaziyyat', 'Normal paylanma')['kind']);
        $this->assertSame('statistics', FigureIntent::for('Математика', 'Медиана и мода')['kind']);
        $this->assertSame('statistics', FigureIntent::for('Math', 'Histograms and box plots')['kind']);
        // A triangle's median is still geometry.
        $this->assertSame('geometry', FigureIntent::for('Riyaziyyat', 'Üçbucağın medianı')['kind']);
        $this->assertSame('figures', FigureIntent::hint('Riyaziyyat', 'Üçbucağın medianı'));
        $this->assertSame('graphs', FigureIntent::hint('Riyaziyyat', 'Median və moda'));
        $this->assertSame('graphs', FigureIntent::hint('Riyaziyyat', 'Normal paylanma'));
        // A stats figure fits a question about data even where figures are not planned.
        $this->assertNull(FigureIntent::misfit(['kind' => 'stats', 'plot' => 'box'], 'Verilən məlumatın medianını tapın.', FigureIntent::NONE));
    }

    public function test_subject_defaults_when_no_term_matches(): void
    {
        $this->assertSame(['kind' => 'physics', 'share' => 0.25, 'kinds' => ['nucleus', 'atommodel', 'atom']], FigureIntent::for('Fizika', 'Atomun quruluşu'));
        $this->assertSame(['physics', 'circuit', 'projectile', 'motion', 'machine'], FigureIntent::for('Fizika', 'Ölçü vahidləri')['kinds']);
        $this->assertSame(['kind' => 'map', 'share' => 0.2], FigureIntent::for('Coğrafiya', 'Əhali'));
    }

    public function test_a_physics_topic_is_offered_its_own_drawings(): void
    {
        $this->assertSame(['projectile', 'motion'], FigureIntent::for('Fizika', 'Kinematika: üfüqi atılan cisim', null, 9)['kinds']);
        $this->assertSame(['machine'], FigureIntent::for('Fizika', 'Sadə mexanizmlər: ling, blok', null, 7)['kinds']);
        $this->assertSame(['circuit', 'ohm'], FigureIntent::for('Физика', 'Закон Ома для участка цепи')['kinds']);
    }

    public function test_topics_that_are_not_drawn_get_none(): void
    {
        foreach ([
            ['Riyaziyyat', 'Kəsrlər'],
            ['Riyaziyyat', 'Kvadrat tənliklər'],
            ['Riyaziyyat', 'Kub kökü'],
            ['Riyaziyyat', 'Faiz'],
            ['Tarix', 'Üçbucaq ticarəti'],
            ['Azərbaycan dili', 'Bucaq'],
            ['', 'Present Simple'],
        ] as [$subject, $topic]) {
            $this->assertSame(FigureIntent::NONE, FigureIntent::for($subject, $topic), "{$subject}: {$topic}");
        }
    }

    public function test_biology_and_chemistry_draw_from_the_library_where_they_fit(): void
    {
        // Biology shows its structures like a textbook; chemistry a few figures, never forced.
        $this->assertSame(['kind' => 'biology', 'share' => 0.3], FigureIntent::for('Biologiya', 'Hüceyrə'));
        $this->assertSame(['kind' => 'chemistry', 'share' => 0.3], FigureIntent::for('Kimya', 'Kimyəvi formullar'));
        $this->assertTrue(FigureIntent::forced(FigureIntent::for('Biologiya', 'Ürək')));
        $this->assertFalse(FigureIntent::forced(FigureIntent::for('Kimya', 'Spirtlər')));
        // A biology question about a structure the library draws wants it; a fact or a definition does not.
        $this->assertTrue(FigureIntent::wantsFigure('Ürəyin sağ mədəciyindən hansı damar başlayır?', 'biology'));
        $this->assertTrue(FigureIntent::wantsFigure('Çiçəyin dişiciyi hansı hissələrdən ibarətdir?', 'biology'));
        $this->assertFalse(FigureIntent::wantsFigure('Fotosintez nədir?', 'biology'));
        $this->assertFalse(FigureIntent::wantsFigure('Darvinin təkamül nəzəriyyəsinin əsas müddəaları hansılardır?', 'biology'));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Biologiya', 'Ürək', 'şəkilsiz'));
    }

    public function test_the_teacher_can_say_no_figures(): void
    {
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Riyaziyyat', 'Üçbucaq', 'Şəkilsiz olsun'));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Математика', 'Треугольники', 'без рисунков'));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Math', 'Triangles', 'no figures please'));
    }

    public function test_the_target_has_a_ceiling(): void
    {
        $geometry = ['kind' => 'geometry', 'share' => 0.7];
        $this->assertSame(8, FigureIntent::target($geometry, 12));
        $this->assertSame(4, FigureIntent::target($geometry, 5));
        $this->assertSame(1, FigureIntent::target($geometry, 2), 'never both of two');
        $this->assertSame(1, FigureIntent::target($geometry, 1));
        $this->assertSame(0, FigureIntent::target(FigureIntent::NONE, 12));
        $this->assertSame(4, FigureIntent::target(['kind' => 'graphs', 'share' => 0.4], 10));
        foreach (range(2, 40) as $n) {
            $this->assertLessThan($n, FigureIntent::target(['kind' => 'geometry', 'share' => 1.0], $n), 'never every question');
        }
    }

    public function test_a_question_wants_a_figure_only_when_it_is_about_a_concrete_drawn_thing(): void
    {
        $this->assertTrue(FigureIntent::wantsFigure('ABC üçbucağında AB = 5 sm, BC = 7 sm. Sahəni tapın.', 'geometry'));
        $this->assertTrue(FigureIntent::wantsFigure('В треугольнике ABC угол C равен 90°. Найдите AB.', 'geometry'));
        $this->assertTrue(FigureIntent::wantsFigure('Cismə 10 N qüvvə təsir edir. Təcili tapın.', 'physics'));
        $this->assertFalse(FigureIntent::wantsFigure('Üçbucaq nədir?', 'geometry'), 'a definition');
        $this->assertFalse(FigureIntent::wantsFigure('Hansı üçbucaq bərabəryanlı adlanır?', 'geometry'), 'a term');
        $this->assertFalse(FigureIntent::wantsFigure('Üçbucağın sahəsinin düsturu hansıdır?', 'geometry'), 'a formula to recall');
        $this->assertFalse(FigureIntent::wantsFigure('2/3 + 1/6 cəmini tapın.', 'geometry'), 'not about a shape');
        $this->assertFalse(FigureIntent::wantsFigure('ABC üçbucağında AB = 5.', 'nonsense'));
    }

    public function test_fractions_in_the_early_grades_are_a_few_unforced_figures(): void
    {
        $this->assertSame(['kind' => 'fractions', 'share' => 0.2], FigureIntent::for('Riyaziyyat', 'Kəsrlər', null, 6));
        $this->assertSame('fractions', FigureIntent::for('Математика', 'Обыкновенные дроби', null, 5)['kind']);
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Riyaziyyat', 'Rasional kəsrlər', null, 8), 'algebra from grade 7');
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Riyaziyyat', 'Kəsrlər'), 'no grade: text');
        $this->assertFalse(FigureIntent::forced(['kind' => 'fractions', 'share' => 0.2]));
        $this->assertTrue(FigureIntent::forced(['kind' => 'geometry', 'share' => 0.7]));
        $this->assertFalse(FigureIntent::forced(FigureIntent::NONE));
    }

    public function test_a_figure_of_the_wrong_kind_for_its_question_is_a_misfit(): void
    {
        $chart = ['kind' => 'chart', 'chart' => 'bar', 'categories' => ['Rənglənmiş', 'Rənglənməmiş'], 'series' => [['values' => [3, 5]]]];
        $fraction = ['kind' => 'fraction', 'shape' => 'bar', 'parts' => 8, 'shaded' => 3];
        $shaded = 'Şəkildə rənglənmiş hissə bütün fiqurun hansı hissəsidir?';
        $fractions = ['kind' => 'fractions', 'share' => 0.2];

        // A shaded shape is never a chart, whatever the topic.
        $this->assertNotNull(FigureIntent::misfit($chart, $shaded, $fractions));
        $this->assertNotNull(FigureIntent::misfit($chart, 'Какая часть фигуры закрашена?', ['kind' => 'geometry', 'share' => 0.7]));
        $this->assertNull(FigureIntent::misfit($fraction, $shaded, $fractions));
        // An integral's shaded area is a graph, and fine.
        $this->assertNull(FigureIntent::misfit(['kind' => 'graph', 'functions' => [['expr' => 'x^2']]], 'Şəkildə rənglənmiş fiqurun sahəsini tapın.', ['kind' => 'graphs', 'share' => 0.4]));
        // A topic that is not drawn: the kind must be one the question talks about.
        $this->assertNotNull(FigureIntent::misfit($chart, '3/4 kəsrini sadələşdirin.', FigureIntent::NONE));
        $this->assertNull(FigureIntent::misfit($chart, 'Sorğunun nəticələri diaqramda verilib. Neçə şagird futbolu seçib?', FigureIntent::NONE));
        $this->assertNotNull(FigureIntent::misfit(['kind' => 'map', 'area' => 'AZ'], 'x + 5 = 12 tənliyini həll edin.', FigureIntent::NONE));
        $this->assertNull(FigureIntent::misfit(['kind' => 'image', 'file' => 'a.jpg'], 'Hansı orqandır?', FigureIntent::NONE));
        // A drawn topic leaves the choice to the writer.
        $this->assertNull(FigureIntent::misfit(['kind' => 'map', 'area' => 'AZ'], 'Kür çayı hansı rəqəmlə göstərilib?', ['kind' => 'map', 'share' => 0.3]));
    }

    public function test_programming_functions_are_code_not_graphs(): void
    {
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('Python', 'Python funksiyaları'));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('İnformatika', 'Funksiyalar', null, 10));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('', 'Функции в Python'));
        $this->assertSame(FigureIntent::NONE, FigureIntent::for('', 'function-lar', 'proqramlaşdırma, 15 yaş'));
        $this->assertSame(['kind' => 'graphs', 'share' => 0.4], FigureIntent::for('Riyaziyyat', 'Kvadratik funksiya'));
        $this->assertSame('graphs', FigureIntent::for('', 'Python ilə funksiyanın qrafiki')['kind'], 'graphs asked for');
        $this->assertSame('graphs', FigureIntent::for('Python', 'Python, matplotlib ilə qrafiklər')['kind'], 'a plotting library asked for');
        $this->assertSame('graphs', FigureIntent::for('İnformatika', 'Funksiyalar', 'qrafikli olsun')['kind']);
        $this->assertSame('graphs', FigureIntent::for('', 'Python', 'with charts')['kind']);
        $this->assertTrue(FigureIntent::isProgramming('Python', 'Funksiyalar'));
        $this->assertFalse(FigureIntent::isProgramming('Riyaziyyat', 'Kvadratik funksiya'));
        // A plot slipped into a code question goes.
        $this->assertNotNull(FigureIntent::misfit(['kind' => 'graph', 'functions' => [['expr' => '2x+1']]], 'Write Python code that plots y = 2x + 1.', FigureIntent::NONE));
    }
}
