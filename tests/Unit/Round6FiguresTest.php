<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\MotionAndAtoms;
use Tests\TestCase;

class Round6FiguresTest extends TestCase
{
    public function test_the_numbers(): void
    {
        $this->assertEqualsWithDelta(2 * M_PI * sqrt(0.1), MotionAndAtoms::value(FigureSpec::clean(['kind' => 'oscillation', 'setup' => 'pendulum', 'length' => 1, 'unknown' => 'T'])), 1e-9);
        // A period given, the length asked: 2 s at g = 10 is about 1.013 m.
        $l = FigureSpec::clean(['kind' => 'oscillation', 'setup' => 'pendulum', 'period' => 2, 'unknown' => 'l']);
        $this->assertEqualsWithDelta(10 / M_PI ** 2, MotionAndAtoms::value($l), 1e-5);
        $this->assertEqualsWithDelta(1.89, MotionAndAtoms::value(FigureSpec::clean(['kind' => 'nucleus', 'setup' => 'levels', 'transitions' => [['from' => 3, 'to' => 2]], 'unknown' => 'E'])), 1e-9);
        $this->assertEqualsWithDelta(125, MotionAndAtoms::value(FigureSpec::clean(['kind' => 'nucleus', 'setup' => 'decay', 'n0' => 1000, 'half' => 2, 'at' => 6, 'unknown' => 'N'])), 1e-9);
        $this->assertEqualsWithDelta(91, MotionAndAtoms::value(FigureSpec::clean(['kind' => 'nucleus', 'setup' => 'chain', 'z' => 92, 'a' => 238, 'steps' => ['alpha', 'beta'], 'unknown' => 'Z'])), 1e-9);
        $c = FigureSpec::clean(['kind' => 'collision', 'masses' => [2, 1], 'before' => [3, 0], 'stick' => true, 'unknown' => 'u']);
        $this->assertEqualsWithDelta(2, MotionAndAtoms::value($c), 1e-9);
        $this->assertEqualsWithDelta(8, MotionAndAtoms::value(FigureSpec::clean(['kind' => 'circular', 'radius' => 2, 'speed' => 4, 'unknown' => 'a'])), 1e-9);
        foreach ([$c, $l, FigureSpec::clean(['kind' => 'nucleus', 'setup' => 'decay', 'n0' => 1000, 'half' => 2, 'at' => 6, 'unit' => 'd', 'unknown' => 'N'])] as $f) {
            $this->assertEquals(FigureSpec::clean($f), OpenRouterService::figureFrom(OpenRouterService::figureForModel($f)));
        }
    }

    public function test_keys_and_topics(): void
    {
        $c = FigureSpec::clean(['kind' => 'collision', 'masses' => [2, 1], 'before' => [3, 0], 'stick' => true, 'unknown' => 'u']);
        $q = ['type' => 'mcq', 'prompt' => 'Kütləsi 2 kq olan, 3 m/s sürətlə hərəkət edən araba, kütləsi 1 kq olan sükunətdəki arabaya dəyib onunla birləşir. Birlikdə sürətləri nə qədərdir?', 'options' => ['1 m/s', '2 m/s', '3 m/s'], 'answer' => '3 m/s', 'figure' => $c];
        $this->assertSame('2 m/s', app(AnswerChecker::class)->checkLight($q, $note)['answer']);
        $this->assertContains('oscillation', FigureIntent::for('Fizika', 'Mexaniki rəqslər, riyazi rəqqas', null, 9)['kinds']);
        $this->assertContains('collision', FigureIntent::for('Fizika', 'Impuls, impulsun saxlanma qanunu', null, 9)['kinds']);
        $this->assertContains('circular', FigureIntent::for('Fizika', 'Çevrə üzrə bərabərsürətli hərəkət', null, 9)['kinds']);
    }

    public function test_a_circle_with_only_its_period(): void
    {
        $c = FigureSpec::clean(['kind' => 'circular', 'radius' => 0, 'speed' => 0, 'period' => 0.5, 'unknown' => 'f', 'show' => ['values' => true]]);
        $this->assertEqualsWithDelta(2, MotionAndAtoms::value($c), 1e-9);
        $this->assertFalse($c['show']['values']);
    }
}
