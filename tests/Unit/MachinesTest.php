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

    public function test_an_inclined_plane(): void
    {
        $up = FigureSpec::clean(['kind' => 'machine', 'machine' => 'incline', 'length' => 2, 'height' => 0.5, 'load' => 100, 'unknown' => 'effort']);
        $this->assertEqualsWithDelta(25, Machines::value($up), 1e-9);
        // The height to find comes from the pull the problem gives: 25 N up a 2 m slope lifts 100 N by 0.5 m.
        $h = FigureSpec::clean(['kind' => 'machine', 'machine' => 'incline', 'length' => 2, 'height' => 1, 'load' => 100, 'effort' => 25, 'unknown' => 'h']);
        $this->assertEqualsWithDelta(0.5, Machines::value($h), 1e-9);
        $this->assertEquals($up, OpenRouterService::figureFrom(OpenRouterService::figureForModel($up)));
        $q = ['type' => 'mcq', 'prompt' => 'Uzunluğu 2 m, hündürlüyü 0,5 m olan maili müstəvi ilə 100 N çəkisi olan yük qaldırılır. Lazım olan F qüvvəsini tapın.',
            'options' => ['50 N', '25 N', '200 N', '400 N'], 'answer' => '50 N', 'figure' => $up];
        $this->assertSame('25 N', app(AnswerChecker::class)->checkMachine($q, $note)['answer']);
    }

    public function test_pulleys_drawn_as_a_hanging_body_become_pulleys(): void
    {
        $hanging = ['v' => 1, 'kind' => 'construction', 'objects' => [], 'scene' => ['scene' => 'hanging']];
        $this->assertTrue(Machines::misdrawnPulley($hanging, 'Şəkildə təsvir olunan tərpənən blok qüvvədə neçə dəfə qazanc verir?'));
        $this->assertFalse(Machines::misdrawnPulley($hanging, 'Sapdan asılmış cismə təsir edən qüvvələr.'));
        $this->assertSame('movable', Machines::pulleyFor('Şəkildə təsvir olunan tərpənən blok qüvvədə neçə dəfə qazanc verir?')['setup']);
        $this->assertSame('fixed', Machines::pulleyFor('Tərpənməz blok hansı funksiyanı yerinə yetirir?')['setup']);
        $this->assertSame(4, Machines::pulleyFor('Şəkildə təsvir olunan polispast 4 blokdan ibarətdir.')['ropes']);
        // Both kinds compared: no single drawing fits.
        $this->assertNull(Machines::pulleyFor('Tərpənən və tərpənməz bloklar arasındakı fərq nədir?'));
    }

    public function test_a_wheel_and_axle_and_efficiency(): void
    {
        $w = FigureSpec::clean(['kind' => 'machine', 'machine' => 'wheel', 'radius' => 0.5, 'axle' => 0.1, 'load' => 500, 'unknown' => 'effort']);
        $this->assertEqualsWithDelta(100, Machines::value($w), 1e-9);
        $this->assertEqualsWithDelta(125, Machines::value(['efficiency' => 80] + $w), 1e-9);
        // The efficiency to find comes from the pull the problem gives: 50 N up a 5 m slope, 2 m high, 100 N load.
        $e = FigureSpec::clean(['kind' => 'machine', 'machine' => 'incline', 'length' => 5, 'height' => 2, 'load' => 100, 'effort' => 50, 'unknown' => 'eta']);
        $this->assertEqualsWithDelta(80, Machines::value($e), 1e-6);
        $this->assertEquals($w, OpenRouterService::figureFrom(OpenRouterService::figureForModel($w)));
    }

    public function test_a_load_given_as_a_mass_is_answered_in_kg(): void
    {
        // A movable pulley, a 50 N pull: the load is 100 N, a mass of 10 kg.
        $f = FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => 'movable', 'effort' => 50, 'unknown' => 'load', 'mass' => true]);
        $q = ['type' => 'mcq', 'prompt' => 'Tərpənən blokla 50 N qüvvə ilə hansı kütləli yük qaldırmaq olar?', 'options' => ['5 kq', '10 kq', '25 kq'], 'answer' => '5 kq', 'figure' => $f];
        $this->assertSame('10 kq', app(AnswerChecker::class)->checkMachine($q, $note)['answer']);
    }

    public function test_names_units_and_language_are_kept(): void
    {
        $f = FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => 'fixed', 'load' => 200, 'labels' => ['load' => 'P', 'bogus' => 'x'], 'cm' => true, 'show' => ['dims' => false]]);
        $this->assertSame(['load' => 'P'], $f['labels']);
        $this->assertTrue($f['cm']);
        $this->assertSame('az', FigureSpec::withUnitsIn($f, 'Azerbaijani')['lang']);
        $this->assertSame('ru', FigureSpec::withUnitsIn($f, 'ru')['lang']);
        // A throw and a motion graph too; a map's language is its own business.
        $this->assertSame('ru', FigureSpec::withUnitsIn(FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 30]), 'Russian')['lang']);
        $this->assertSame('ru', FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [4, 8]], 'lang' => 'ru'])['lang']);
        $this->assertArrayNotHasKey('lang', FigureSpec::withUnitsIn(['kind' => 'venn', 'sets' => ['A', 'B']], 'ru'));
    }

    public function test_the_models_masses_and_slips(): void
    {
        // The model writes a 20 kg hanging load as 20 and points the pull up: a 200 N load, F2 down, 50 N.
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'machine';
        $model['machine'] = ['type' => 'lever', 'length' => 1, 'pivot' => 0.2, 'mass' => true, 'g' => 10, 'unknown' => 'F2', 'values' => false,
            'forces' => [['at' => 0, 'size' => 20, 'up' => false, 'box' => true], ['at' => 1, 'size' => 1, 'up' => true, 'box' => false]]] + $model['machine'];
        $f = OpenRouterService::figureFrom($model);
        $this->assertEquals(200, $f['forces'][0]['size']);
        $this->assertArrayNotHasKey('up', $f['forces'][1]);
        $this->assertEqualsWithDelta(50, Machines::value($f), 1e-9);
        // And back: the model sees the mass it wrote.
        $this->assertEquals(20, OpenRouterService::figureForModel($f)['machine']['forces'][0]['size']);
    }

    public function test_the_asked_quantity_is_found_when_the_model_marks_none(): void
    {
        // As the model drew it: a load of unknown mass on the short arm, the 150 N pull pointing the wrong way.
        $f = FigureSpec::clean(['kind' => 'machine', 'machine' => 'lever', 'length' => 1.2, 'pivot' => 0.4, 'mass' => true, 'show' => ['values' => true],
            'forces' => [['at' => 0, 'size' => 1, 'box' => true], ['at' => 1.2, 'size' => 150, 'up' => true]]]);
        $asked = Machines::withAskedUnknown($f, 'Böyük qolun uzunluğu 0.8 m, ona tətbiq olunan qüvvə 150 N, kiçik qolun uzunluğu 0.4 m-dir. Yükün kütləsini tapın.');
        $this->assertSame('F1', $asked['unknown']);
        $this->assertEqualsWithDelta(300, Machines::value($asked), 1e-9);
        $q = ['type' => 'mcq', 'prompt' => 'Yükün kütləsini tapın: 150 N, 0.8 m, 0.4 m.', 'options' => ['60 kq', '30 kq', '20 kq'], 'answer' => '60 kq', 'figure' => $asked];
        $this->assertSame('30 kq', app(AnswerChecker::class)->checkMachine($q, $note)['answer']);
    }

    public function test_the_reviewer_is_told_the_machine(): void
    {
        $this->assertStringContainsString('F2 = 20', Machines::describe($this->lever()));
    }
}
