<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureSpec;
use App\Support\Machines;
use Tests\TestCase;

class MachinesTest extends TestCase
{
    private function lever(array $more = []): array
    {
        return FigureSpec::clean(array_merge(['kind' => 'machine', 'machine' => 'lever', 'length' => 1, 'pivot' => 0.4,
            'forces' => [['at' => 0, 'size' => 30], ['at' => 1, 'size' => 5]], 'unknown' => 'F2'], $more));
    }

    public function test_the_unknown_is_worked_out_as_the_frontend_does(): void
    {
        $this->assertEqualsWithDelta(20, Machines::value($this->lever()), 1e-9);
        $this->assertEqualsWithDelta(0.3, Machines::value($this->lever(['forces' => [['at' => 0, 'size' => 30], ['at' => 1, 'size' => 40]], 'unknown' => 'l2'])), 1e-9);
        $this->assertNull(Machines::value(FigureSpec::clean(['kind' => 'machine', 'machine' => 'lever', 'length' => 2, 'pivot' => 0.5,
            'forces' => [['at' => 0, 'size' => 60], ['at' => 1, 'size' => 20], ['at' => 1.8, 'size' => 10]], 'unknown' => 'l3'])));
        $this->assertEqualsWithDelta(100, Machines::value(FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => 'tackle', 'ropes' => 4, 'load' => 400, 'unknown' => 'effort'])), 1e-9);
        $this->assertEqualsWithDelta(0.05, Machines::value(FigureSpec::clean(['kind' => 'machine', 'machine' => 'spring', 'k' => 200, 'force' => 10, 'unknown' => 'x'])), 1e-9);
    }

    public function test_a_given_the_drawing_does_not_keep_becomes_one_it_does(): void
    {
        // Find the load a 50 N pull lifts with a movable pulley: the load is 100 N.
        $p = FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => 'movable', 'effort' => 50, 'unknown' => 'load']);
        $this->assertSame(100, (int) $p['load']);
        // Find k from F = 10 N and x = 0.05 m.
        $s = FigureSpec::clean(['kind' => 'machine', 'machine' => 'spring', 'force' => 10, 'x' => 0.05, 'unknown' => 'k']);
        $this->assertEqualsWithDelta(200, $s['k'], 1e-6);
        $this->assertNull(FigureSpec::clean(['kind' => 'machine', 'machine' => 'lever', 'length' => 1, 'forces' => [['at' => 0, 'size' => 3]]]));
    }

    public function test_the_model_shape_round_trips(): void
    {
        foreach ([
            $this->lever(['show' => ['values' => true]]),
            FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => 'tackle', 'ropes' => 4, 'load' => 400, 'unknown' => 'load', 'show' => ['values' => true]]),
            FigureSpec::clean(['kind' => 'machine', 'machine' => 'spring', 'view' => 'graph', 'k' => 200, 'force' => 10, 'unknown' => 'k', 'show' => ['values' => true]]),
        ] as $figure) {
            $this->assertEquals($figure, OpenRouterService::figureFrom(OpenRouterService::figureForModel($figure)));
        }
    }

    public function test_the_key_is_checked_against_the_machine(): void
    {
        $checker = app(AnswerChecker::class);
        $q = [
            'type' => 'mcq',
            'prompt' => 'Lingin sol ucuna 30 N qüvvə təsir edir, sol qolu 40 sm, sağ qolu 60 sm-dir. Ling tarazlıqdadırsa, sağ ucdakı F₂ qüvvəsini tapın.',
            'options' => ['45 N', '20 N', '30 N', '18 N'],
            'answer' => '45 N',
            'figure' => $this->lever(),
        ];
        $this->assertSame('20 N', $checker->checkMachine($q, $note)['answer']);
        $this->assertNotNull($note);

        // A stretch in centimetres agrees with the drawing's metres.
        $spring = ['type' => 'fill_blank', 'prompt' => 'Sərtliyi 200 N/m olan yaya 10 N qüvvə təsir edir. Yay nə qədər uzanar?', 'answer' => '5 sm',
            'figure' => FigureSpec::clean(['kind' => 'machine', 'machine' => 'spring', 'k' => 200, 'force' => 10, 'unknown' => 'x'])];
        $this->assertSame('calc', $checker->checkMachine($spring, $note)['meta']['verified']);

        // The problem's numbers are not the drawing's: not checked against it.
        $other = ['prompt' => 'Lingin sol ucuna 50 N qüvvə təsir edir, qolları 20 sm və 80 sm-dir. F₂ nədir?'] + $q;
        $this->assertSame('45 N', $checker->checkMachine($other, $note)['answer']);
    }

    public function test_the_reviewer_is_told_the_machine(): void
    {
        $this->assertStringContainsString('F2 = 20', Machines::describe($this->lever()));
    }
}
