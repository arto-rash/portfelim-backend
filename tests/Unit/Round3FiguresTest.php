<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\HeatCurve;
use App\Support\Optics;
use App\Support\Waves;
use Tests\TestCase;

class Round3FiguresTest extends TestCase
{
    public function test_a_wave_comes_to_the_book_numbers(): void
    {
        $w = FigureSpec::clean(['kind' => 'wave', 'wave' => 'transverse', 'length' => 4, 'amplitude' => 0.5, 'period' => 2, 'unknown' => 'v']);
        $this->assertEqualsWithDelta(2, Waves::value($w), 1e-9);
        $this->assertEqualsWithDelta(0.5, Waves::value(['unknown' => 'f'] + $w), 1e-9);
        $this->assertNull(FigureSpec::clean(['kind' => 'wave', 'wave' => 'transverse', 'amplitude' => 1]));
        $this->assertEquals($w, OpenRouterService::figureFrom(OpenRouterService::figureForModel($w)));

        $q = ['type' => 'mcq', 'prompt' => 'Şəkildə dalğa göstərilmişdir. Rəqs periodu 2 s-dirsə, dalğanın yayılma sürətini tapın.', 'options' => ['2 m/s', '8 m/s', '4 m/s'], 'answer' => '8 m/s', 'figure' => $w];
        $this->assertSame('2 m/s', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_light_by_snells_law_and_the_lens_formula(): void
    {
        $r = FigureSpec::clean(['kind' => 'optics', 'setup' => 'refraction', 'n1' => 1, 'n2' => 1.5, 'angle' => 30, 'unknown' => 'beta']);
        $this->assertEqualsWithDelta(19.47, Optics::value($r), 0.01);
        $this->assertEqualsWithDelta(41.81, Optics::value(FigureSpec::clean(['kind' => 'optics', 'setup' => 'refraction', 'n1' => 1.5, 'n2' => 1, 'unknown' => 'critical'])), 0.01);
        $this->assertEqualsWithDelta(38.47, Optics::value(FigureSpec::clean(['kind' => 'optics', 'setup' => 'prism', 'apex' => 60, 'n' => 1.5, 'angle' => 40, 'unknown' => 'deviation'])), 0.01);
        $two = FigureSpec::clean(['kind' => 'optics', 'setup' => 'lenses', 'lenses' => [['x' => 0, 'f' => 10], ['x' => 25, 'f' => 10]], 'object' => ['x' => -20, 'h' => 3], 'unknown' => 'image']);
        $this->assertEqualsWithDelta(-10, Optics::value($two), 1e-9);
        $this->assertEquals($two, OpenRouterService::figureFrom(OpenRouterService::figureForModel($two)));

        $lens = FigureSpec::clean(['kind' => 'optics', 'setup' => 'lenses', 'lenses' => [['x' => 0, 'f' => 10]], 'object' => ['x' => -30, 'h' => 4], 'unknown' => 'image']);
        $q = ['type' => 'fill_blank', 'prompt' => 'Fokus məsafəsi 10 sm olan toplayıcı linzadan 30 sm məsafədə cisim var. Xəyal linzadan hansı məsafədə alınar?', 'answer' => '20 sm', 'figure' => $lens];
        $this->assertSame('15', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_a_heating_curve_answers_its_change_of_state(): void
    {
        $f = FigureSpec::clean(['kind' => 'heating', 'points' => [[0, -20], [4, 0], [10, 0], [16, 100], [22, 100]], 'letters' => true]);
        $this->assertSame(0.0, HeatCurve::asked($f, 'Qrafikə görə maddənin ərimə temperaturu nə qədərdir?'));
        $this->assertSame(100.0, HeatCurve::asked($f, 'Qaynama temperaturunu tapın.'));
        $this->assertSame(6.0, HeatCurve::asked($f, 'Ərimə prosesi neçə dəqiqə davam etmişdir?'));
        // Freezing is not on a heating curve; two states at once is not one answer.
        $this->assertNull(HeatCurve::asked($f, 'Bərkimə temperaturu nədir?'));
        $this->assertNull(HeatCurve::asked($f, 'Ərimə və qaynama temperaturlarının fərqi?'));
        $cool = FigureSpec::clean(['kind' => 'heating', 'points' => [[0, 250], [5, 232], [15, 232], [20, 150]]]);
        $this->assertSame(232.0, HeatCurve::asked($cool, 'Qalayın kristallaşma temperaturu neçədir?'));
        $this->assertEquals($f, OpenRouterService::figureFrom(OpenRouterService::figureForModel($f)));
    }

    public function test_topics_get_their_drawings(): void
    {
        $this->assertSame(['wave'], FigureIntent::for('Fizika', 'Mexaniki dalğalar: dalğa uzunluğu, tezlik', null, 9)['kinds']);
        $this->assertSame(['heating'], FigureIntent::for('Fizika', 'Ərimə və qaynama', null, 8)['kinds']);
        $this->assertSame(['physics', 'optics'], FigureIntent::for('Fizika', 'İşığın sınması, prizma, linzalar', null, 8)['kinds']);
    }

    public function test_a_topic_touching_everything_still_fits_the_provider(): void
    {
        $intent = FigureIntent::for('Fizika', 'İllik təkrar: qüvvə, kinematika, ling, elektrik dövrəsi, linza, dalğa, ərimə', null, 9);
        $this->assertCount(9, array_unique($intent['kinds']));
        $kinds = (new \ReflectionMethod(OpenRouterService::class, 'figureKinds'))->invoke(null, ['figure_intent' => $intent]);
        $schema = (new \ReflectionMethod(OpenRouterService::class, 'figureSchema'))->invoke(null, $kinds);
        $this->assertLessThanOrEqual(7000, strlen(json_encode($schema)));
        $this->assertContains('physics', $kinds);
    }

    public function test_a_wave_asked_to_be_read_off_stops_writing_its_values(): void
    {
        $w = FigureSpec::clean(['kind' => 'wave', 'wave' => 'transverse', 'length' => 8, 'period' => 4, 'amplitude' => 0.5, 'show' => ['values' => true]]);
        $this->assertFalse(Waves::withoutAnswers($w, 'Şəkildəki dalğanın amplitudunu, periodunu və dalğa uzunluğunu təyin edin.')['show']['values']);
        // Only λ left out: it is what is asked.
        $one = Waves::withoutAnswers($w, 'Periodu 4 s, amplitudu 0,5 m olan dalğanın uzunluğunu tapın.');
        $this->assertSame('lambda', $one['unknown']);
        // Everything given: the values stay.
        $this->assertTrue(Waves::withoutAnswers($w, 'λ = 8 m, T = 4 s, A = 0,5 m. Sürəti tapın.')['show']['values']);
    }
}
