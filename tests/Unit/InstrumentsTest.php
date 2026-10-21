<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\Instruments;
use Tests\TestCase;

class InstrumentsTest extends TestCase
{
    public function test_readings_and_divisions(): void
    {
        $c = FigureSpec::clean(['kind' => 'instrument', 'instrument' => 'cylinder', 'value' => 65, 'unknown' => 'division']);
        $this->assertEqualsWithDelta(5, Instruments::value($c), 1e-9);
        $r = FigureSpec::clean(['kind' => 'instrument', 'instrument' => 'ruler', 'start' => 2, 'value' => 7.4, 'unknown' => 'reading']);
        $this->assertEqualsWithDelta(5.4, Instruments::value($r), 1e-9);
        // A scale that cannot hold the reading falls back to the usual one.
        $this->assertArrayNotHasKey('max', FigureSpec::clean(['kind' => 'instrument', 'instrument' => 'dynamometer', 'min' => 0, 'max' => 2, 'value' => 3]));
        $this->assertEquals($r, OpenRouterService::figureFrom(OpenRouterService::figureForModel($r)));
        $q = ['type' => 'mcq', 'prompt' => 'Menzurkanın bölgü qiyməti nədir?', 'options' => ['10 ml', '5 ml', '20 ml'], 'answer' => '10 ml', 'figure' => $c];
        $this->assertSame('5 ml', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
    }

    public function test_atom_models_and_topics(): void
    {
        $b = FigureSpec::clean(['kind' => 'atommodel', 'model' => 'bohr', 'from' => 3, 'to' => 2]);
        $this->assertEquals($b, OpenRouterService::figureFrom(OpenRouterService::figureForModel($b)));
        $this->assertTrue(FigureSpec::clean(['kind' => 'atom', 'z' => 11, 'physics' => true])['physics']);
        $this->assertSame(['instrument'], FigureIntent::for('Fizika', 'Ölçü cihazları, bölgü qiyməti', null, 6)['kinds']);
        $this->assertContains('atommodel', FigureIntent::for('Fizika', 'Rezerford təcrübəsi, atomun planetar modeli', null, 11)['kinds']);
    }
}
