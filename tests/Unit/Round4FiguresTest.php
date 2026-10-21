<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\Energy;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\Magnets;
use App\Support\Ohm;
use App\Support\Pressure;
use Tests\TestCase;

class Round4FiguresTest extends TestCase
{
    public function test_pressure_works_out_as_drawn(): void
    {
        $this->assertEqualsWithDelta(3000, Pressure::value(FigureSpec::clean(['kind' => 'pressure', 'setup' => 'vessels', 'rho' => 1000, 'depth' => 0.3, 'unknown' => 'p'])), 1e-9);
        $u = FigureSpec::clean(['kind' => 'pressure', 'setup' => 'utube', 'rho1' => 800, 'rho2' => 1000, 'h1' => 0.1, 'unknown' => 'h2']);
        $this->assertEqualsWithDelta(0.08, Pressure::value($u), 1e-9);
        $p = FigureSpec::clean(['kind' => 'pressure', 'setup' => 'press', 'f1' => 100, 's1' => 5, 's2' => 100, 'unknown' => 'f2']);
        $this->assertEqualsWithDelta(2000, Pressure::value($p), 1e-9);
        $this->assertEquals($p, OpenRouterService::figureFrom(OpenRouterService::figureForModel($p) + []));
        $q = ['type' => 'mcq', 'prompt' => 'Hidravlik presin kiçik porşeninin sahəsi 5 sm², böyük porşeninin sahəsi 100 sm²-dir. Kiçik porşenə 100 N qüvvə təsir edir. Böyük porşenə təsir edən qüvvəni tapın.', 'options' => ['500 N', '2000 N', '20 N'], 'answer' => '500 N', 'figure' => $p];
        $this->assertSame('2000 N', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
        // In centimetres too: h₂ = 8 cm.
        $q2 = ['type' => 'fill_blank', 'prompt' => 'Sol qolda 10 sm yağ (800 kq/m³), sağda su (1000 kq/m³). h₂ nədir?', 'answer' => '8 sm', 'figure' => $u];
        $this->assertSame('calc', app(AnswerChecker::class)->checkLight($q2, $note)['meta']['verified']);
    }

    public function test_ohms_law_and_energy(): void
    {
        $s = FigureSpec::clean(['kind' => 'ohm', 'wiring' => 'series', 'resistors' => [4, 6], 'voltage' => 12, 'unknown' => 'I']);
        $this->assertEqualsWithDelta(1.2, Ohm::value($s), 1e-9);
        $this->assertEqualsWithDelta(1, Ohm::value(['unknown' => 'R', 'wiring' => 'parallel', 'resistors' => [6, 3, 2]] + $s), 1e-9);
        $this->assertEquals($s, OpenRouterService::figureFrom(OpenRouterService::figureForModel($s)));
        $q = ['type' => 'mcq', 'prompt' => 'Müqaviməti 4 Om və 6 Om olan rezistorlar ardıcıl birləşdirilib, gərginlik 12 V-dur. Dövrədəki cərəyan şiddəti nədir?', 'options' => ['2 A', '1,2 A', '5 A'], 'answer' => '2 A', 'figure' => $s];
        $this->assertSame('1,2 A', app(AnswerChecker::class)->checkLight($q, $note)['answer']);

        $e = FigureSpec::clean(['kind' => 'energy', 'mass' => 2, 'points' => [['h' => 5], ['h' => 2], ['h' => 0]], 'unknown' => 'vC']);
        $this->assertEqualsWithDelta(10, Energy::value($e), 1e-9);
        $this->assertEqualsWithDelta(60, Energy::value(['unknown' => 'EkB'] + $e), 1e-9);
        $this->assertEquals($e, OpenRouterService::figureFrom(OpenRouterService::figureForModel($e)));
    }

    public function test_magnets_and_topics(): void
    {
        $this->assertStringContainsString('left end is the N pole', Magnets::describe(FigureSpec::clean(['kind' => 'magnet', 'setup' => 'coil'])));
        $this->assertNull(FigureSpec::clean(['kind' => 'magnet', 'setup' => 'bar', 'unknown' => 'current'])['unknown'] ?? null);
        $this->assertSame(['pressure'], FigureIntent::for('Fizika', 'Mayelərdə təzyiq, hidravlik pres', null, 7)['kinds']);
        $this->assertSame(['magnet'], FigureIntent::for('Fizika', 'Maqnit sahəsi, sağ əl qaydası', null, 8)['kinds']);
        $this->assertContains('energy', FigureIntent::for('Fizika', 'Kinetik və potensial enerji', null, 8)['kinds']);
    }

    public function test_a_circuit_marked_wrong_gets_the_asked_unknown(): void
    {
        $f = FigureSpec::clean(['kind' => 'ohm', 'wiring' => 'series', 'resistors' => [3], 'voltage' => 12, 'unknown' => 'I']);
        $fixed = Ohm::withAskedUnknown($f, 'Dövrədə 4 A cərəyan şiddəti ölçülür, gərginlik 12 V. Dövrənin ümumi müqavimətini hesablayın.');
        $this->assertSame('R', $fixed['unknown']);
        // Marked right: left alone.
        $this->assertSame('I', Ohm::withAskedUnknown($f, 'Gərginlik 12 V, müqavimət 3 Om. Cərəyan şiddətini tapın.')['unknown']);
    }

    public function test_planned_physics_items_get_the_topics_drawings(): void
    {
        $intent = FigureIntent::for('Fizika', 'Mexaniki enerji: kinetik və potensial enerji', null, 9);
        $kinds = (new \ReflectionMethod(OpenRouterService::class, 'figureKinds'))->invoke(null, ['figure_intent' => $intent, 'write_items' => [['figure' => 'physics']]]);
        $this->assertContains('energy', $kinds);
        $this->assertNotContains('physics', $kinds);
    }
}
