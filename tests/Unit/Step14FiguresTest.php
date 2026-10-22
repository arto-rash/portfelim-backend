<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\EmForce;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\Heat;
use App\Support\Power;
use App\Support\Sound;
use App\Support\Vectors;
use Tests\TestCase;

class Step14FiguresTest extends TestCase
{
    public function test_the_numbers_and_directions(): void
    {
        $c = FigureSpec::clean(['kind' => 'emforce', 'setup' => 'current', 'field' => 'out', 'dir' => 'right', 'b' => 0.5, 'i' => 2, 'l' => 0.4, 'unknown' => 'F']);
        $this->assertEqualsWithDelta(0.4, EmForce::facts($c)['value'], 1e-9);
        $this->assertSame('down', EmForce::facts($c)['force']);
        $this->assertSame('S', EmForce::facts(['setup' => 'induction', 'pole' => 'N', 'motion' => 'out'])['near']);
        $this->assertEqualsWithDelta(1100, EmForce::facts(['setup' => 'transformer', 'n1' => 100, 'n2' => 500, 'u1' => 220, 'unknown' => 'U2'])['value'], 1e-9);
        $this->assertEqualsWithDelta(4.84, Power::facts(['setup' => 'meter', 'before' => 1250.4, 'after' => 1310.9, 'price' => 0.08, 'unknown' => 'cost'])['value'], 1e-9);
        $this->assertEqualsWithDelta(340, Sound::facts(['setup' => 'echo', 'time' => 2, 'speed' => 340, 'unknown' => 's'])['value'], 1e-9);
        $this->assertEqualsWithDelta(44, Heat::facts(['setup' => 'calorimeter', 'bodies' => [['m' => 0.2, 'c' => 4200, 't' => 80], ['m' => 0.3, 'c' => 4200, 't' => 20]], 'unknown' => 't'])['value'], 1e-9);
        $this->assertEqualsWithDelta(5, Vectors::facts(['setup' => 'add', 'vectors' => [['size' => 3, 'angle' => 0], ['size' => 4, 'angle' => 90]], 'unknown' => 'R'])['value'], 1e-9);
        foreach ([$c, FigureSpec::clean(['kind' => 'power', 'setup' => 'lamp', 'u' => 220, 'i' => 0.5, 'unknown' => 'P']), FigureSpec::clean(['kind' => 'heat', 'setup' => 'calorimeter', 'bodies' => [['m' => 0.2, 'c' => 4200, 't' => 80], ['m' => 0.3, 'c' => 4200, 't' => 20]], 'unknown' => 't'])] as $f) {
            $this->assertEquals($f, OpenRouterService::figureFrom(OpenRouterService::figureForModel($f)));
        }
    }

    public function test_keys_and_topics(): void
    {
        $h = FigureSpec::clean(['kind' => 'heat', 'setup' => 'calorimeter', 'bodies' => [['m' => 0.2, 'c' => 4200, 't' => 80], ['m' => 0.3, 'c' => 4200, 't' => 20]], 'unknown' => 't']);
        $q = ['type' => 'mcq', 'prompt' => '80 °C-lik 0,2 kq su ilə 20 °C-lik 0,3 kq su qarışdırılır. Son temperatur nədir?', 'options' => ['50 °C', '44 °C', '40 °C'], 'answer' => '50 °C', 'figure' => $h];
        $this->assertSame('44 °C', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
        $this->assertContains('emforce', FigureIntent::for('Fizika', 'Elektromaqnit induksiyası, Lens qaydası, transformator', null, 9)['kinds']);
        $this->assertContains('heat', FigureIntent::for('Fizika', 'İstilikkeçirmə, konveksiya, şüalanma', null, 8)['kinds']);
        $this->assertContains('heat', FigureIntent::for('Fizika', 'İstilikötürmə növləri', null, 8)['kinds']);
        $this->assertContains('vectors', FigureIntent::for('Fizika', 'Vektorlar, əvəzləyici qüvvə', null, 9)['kinds']);
        // A body in a liquid asked about in words alone is drawn with names, not dropped.
        $this->assertSame(['v' => 1, 'kind' => 'buoyancy', 'setup' => 'float', 'liquid' => 1000, 'show' => ['values' => false]], FigureSpec::clean(['kind' => 'buoyancy', 'setup' => 'float', 'rho' => 0, 'liquid' => 1000, 'volume' => 0]));
        // A force named for its topic is that topic's: an Archimedes test prefers the buoyancy drawing, not a force diagram.
        $this->assertSame(['pressure', 'buoyancy'], FigureIntent::for('Fizika', 'Arximed qüvvəsi və mayelərdə təzyiq', null, 8)['kinds']);
        $this->assertSame('buoyancy', FigureIntent::for('Fizika', 'Arximed qüvvəsi', null, 8)['kinds'][0]);
        $this->assertSame('physics', FigureIntent::for('Fizika', 'Sürtünmə qüvvəsi, Nyuton qanunları', null, 8)['kinds'][0]);
    }
}
