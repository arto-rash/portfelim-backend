<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\Buoyancy;
use App\Support\Charges;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\Gas;
use Tests\TestCase;

class Round5FiguresTest extends TestCase
{
    public function test_archimedes(): void
    {
        $f = FigureSpec::clean(['kind' => 'buoyancy', 'setup' => 'float', 'rho' => 600, 'liquid' => 1000, 'volume' => 200, 'unknown' => 'FA']);
        $this->assertEqualsWithDelta(1.2, Buoyancy::value($f), 1e-9);
        $h = FigureSpec::clean(['kind' => 'buoyancy', 'setup' => 'hang', 'p1' => 5.4, 'liquid' => 1000, 'volume' => 200, 'unknown' => 'P2']);
        $this->assertEqualsWithDelta(3.4, Buoyancy::value($h), 1e-9);
        $this->assertEqualsWithDelta(2700, Buoyancy::value(['unknown' => 'rho'] + $h), 1e-6);
        $this->assertEquals($h, OpenRouterService::figureFrom(OpenRouterService::figureForModel($h)));
        $q = ['type' => 'mcq', 'prompt' => 'Havada çəkisi 5,4 N olan, həcmi 200 sm³ olan cisim suya (1000 kq/m³) tam batırılır. Dinamometr nə göstərər?', 'options' => ['2 N', '3,4 N', '5,4 N'], 'answer' => '2 N', 'figure' => $h];
        $this->assertSame('3,4 N', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_gas_laws(): void
    {
        $g = FigureSpec::clean(['kind' => 'gas', 'axes' => 'pV', 'start' => ['p' => 100, 'V' => 2, 'T' => 300], 'steps' => [['process' => 'isobaric', 'to' => 6]], 'unknown' => 'work']);
        $this->assertEqualsWithDelta(400, Gas::value($g), 1e-9);
        $this->assertEqualsWithDelta(900, Gas::value(['unknown' => 'T2'] + $g), 1e-9);
        $this->assertEquals($g, OpenRouterService::figureFrom(OpenRouterService::figureForModel($g)));
        $q = ['type' => 'fill_blank', 'prompt' => 'Qaz 100 kPa sabit təzyiqdə 2 l-dən 6 l-ə qədər genişlənir (T₁ = 300 K). Qazın gördüyü işi tapın (C).', 'answer' => '600', 'figure' => $g];
        $this->assertSame('400', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_coulomb_and_plates(): void
    {
        $c = FigureSpec::clean(['kind' => 'charges', 'setup' => 'points', 'charges' => [['x' => 0, 'y' => 0, 'q' => 2], ['x' => 3, 'y' => 0, 'q' => -2]], 'unknown' => 'F']);
        $this->assertEqualsWithDelta(4e-5, Charges::value($c), 1e-15);
        $p = FigureSpec::clean(['kind' => 'charges', 'setup' => 'plates', 'voltage' => 200, 'gap' => 2, 'charge' => 4, 'unknown' => 'E']);
        $this->assertEqualsWithDelta(10000, Charges::value($p), 1e-9);
        $this->assertEquals($c, OpenRouterService::figureFrom(OpenRouterService::figureForModel($c)));
    }

    public function test_topics(): void
    {
        $this->assertContains('buoyancy', FigureIntent::for('Fizika', 'Arximed qüvvəsi, cisimlərin üzmə şərti', null, 7)['kinds']);
        $this->assertSame(['gas'], FigureIntent::for('Fizika', 'İdeal qaz, izoproseslər', null, 10)['kinds']);
        $this->assertSame(['charges'], FigureIntent::for('Fizika', 'Kulon qanunu, elektrik sahəsi', null, 10)['kinds']);
    }

    public function test_the_volume_as_problems_give_it(): void
    {
        $this->assertEquals(40, FigureSpec::clean(['kind' => 'buoyancy', 'setup' => 'cylinder', 'v1' => 100, 'v2' => 140, 'unknown' => 'V'])['volume']);
        $this->assertEquals(200, FigureSpec::clean(['kind' => 'buoyancy', 'setup' => 'hang', 'p1' => 5.4, 'p2' => 3.4, 'liquid' => 1000])['volume']);
        $intent = FigureIntent::for('Fizika', 'İdeal qaz qanunları, izoproseslərin qrafikləri', null, 10);
        $kinds = (new \ReflectionMethod(OpenRouterService::class, 'figureKinds'))->invoke(null, ['figure_intent' => $intent, 'write_items' => [['figure' => 'graphs']]]);
        $this->assertContains('gas', $kinds);
        $this->assertNotContains('graph', $kinds);
    }

    public function test_a_gas_without_the_numbers_its_graph_needs_not(): void
    {
        $g = FigureSpec::clean(['kind' => 'gas', 'axes' => 'VT', 'start' => ['p' => 0, 'V' => 2, 'T' => 300], 'steps' => [['process' => 'isobaric', 'to' => 6]], 'unknown' => 'T']);
        $this->assertSame('T2', $g['unknown']);
        $this->assertEqualsWithDelta(900, Gas::value($g), 1e-9);
    }

    public function test_charges_written_in_coulombs(): void
    {
        $c = FigureSpec::clean(['kind' => 'charges', 'setup' => 'points', 'charges' => [['x' => 0, 'y' => 0, 'q' => 2.0e-6], ['x' => 10, 'y' => 0, 'q' => -3.0e-6]], 'unknown' => 'F']);
        $this->assertEqualsWithDelta(2000, $c['charges'][0]['q'], 1e-6);
        // 9·10⁹ · 6·10⁻¹² / 0.01 = 5.4 N.
        $this->assertEqualsWithDelta(5.4, Charges::value($c), 1e-9);
    }

    public function test_plates_without_numbers_are_drawn_named(): void
    {
        $p = FigureSpec::clean(['kind' => 'charges', 'setup' => 'plates', 'voltage' => 0, 'gap' => 2, 'show' => ['values' => true]]);
        $this->assertNotNull($p);
        $this->assertFalse($p['show']['values']);
    }

    public function test_a_gas_step_to_a_temperature(): void
    {
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'gas';
        $model['gas'] = ['axes' => 'VT', 'p' => 100, 'V' => 2, 'T' => 300, 'unknown' => 'V2', 'steps' => [['process' => 'isobaric', 'p' => 0, 'V' => 0, 'T' => 600]]];
        $g = OpenRouterService::figureFrom($model);
        $this->assertEquals(4, $g['steps'][0]['to']);
        $this->assertEqualsWithDelta(4, Gas::value($g), 1e-9);
    }
}
