<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use App\Support\FigureSpec;
use App\Support\Kinematics;
use Tests\TestCase;

class KinematicsTest extends TestCase
{
    public function test_a_throw_comes_to_the_book_numbers(): void
    {
        $m = Kinematics::projectile(['v0' => 20, 'angle' => 30]);
        $this->assertEqualsWithDelta(5, $m['height'], 1e-9);
        $this->assertEqualsWithDelta(2, $m['time'], 1e-9);
        $this->assertEqualsWithDelta(34.641, $m['range'], 1e-3);
        // Horizontally from 45 m: 3 s in the air, 30 m away.
        $h = Kinematics::projectile(['v0' => 10, 'angle' => 0, 'h0' => 45]);
        $this->assertEqualsWithDelta(3, $h['time'], 1e-9);
        $this->assertEqualsWithDelta(30, $h['range'], 1e-9);
        $this->assertEqualsWithDelta(45, $h['height'], 1e-9);
        // The same throw the frontend test checks by hand: 15 m/s, 20°, from 30 m.
        $x = Kinematics::projectile(['v0' => 15, 'angle' => 20, 'h0' => 30]);
        $this->assertEqualsWithDelta(31.32, $x['height'], 0.01);
        $this->assertEqualsWithDelta(42.51, $x['range'], 0.01);
    }

    public function test_figures_are_kept_in_range(): void
    {
        $p = FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 30, 'h0' => 0, 'g' => 9.8, 'show' => ['values' => true, 'bogus' => 1], 'labels' => ['H' => '?']]);
        $this->assertSame(['v' => 1, 'kind' => 'projectile', 'v0' => 20, 'angle' => 30, 'g' => 9.8, 'show' => ['values' => true], 'labels' => ['H' => '?']], $p);
        $this->assertNull(FigureSpec::clean(['kind' => 'projectile', 'v0' => 0, 'angle' => 30]));
        $this->assertNull(FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 120]));

        $g = FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [4, 8], [3, 1], [10, 8], 'x'], 'shade' => [0, 10]]);
        $this->assertSame([[0, 0], [4, 8], [10, 8]], $g['points']);
        $this->assertSame([0, 10], $g['shade']);
        $this->assertNull(FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0]]]));
        // Shading only on a v–t graph.
        $this->assertArrayNotHasKey('shade', FigureSpec::clean(['kind' => 'motion', 'graph' => 's', 'points' => [[0, 0], [4, 8]], 'shade' => [0, 4]]));
    }

    public function test_the_model_shape_round_trips(): void
    {
        foreach ([
            FigureSpec::clean(['kind' => 'projectile', 'v0' => 15, 'angle' => 0, 'h0' => 20, 'at' => 1, 'show' => ['values' => true]]),
            FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [4, 8], [10, 8], [12, 0]], 'shade' => [4, 10]]),
            FigureSpec::clean(['kind' => 'motion', 'graph' => 'a', 'points' => [[0, 2], [5, 2]]]),
        ] as $figure) {
            $model = OpenRouterService::figureForModel($figure);
            $this->assertSame($figure, OpenRouterService::figureFrom($model));
        }
    }

    public function test_the_key_is_checked_against_the_throw(): void
    {
        $checker = app(AnswerChecker::class);
        $q = [
            'type' => 'mcq',
            'prompt' => 'Cisim üfüqə 30° bucaq altında 20 m/s sürətlə atılır. Cismin qalxdığı maksimal hündürlüyü tapın (g = 10 m/s²).',
            'options' => ['5 m', '10 m', '20 m', '2,5 m'],
            'answer' => '10 m',
            'figure' => FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 30, 'show' => ['values' => true]]),
        ];
        $out = $checker->checkKinematics($q, $note);
        $this->assertSame('5 m', $out['answer']);
        $this->assertNotNull($note);
        // The drawing names H instead of writing its value.
        $this->assertSame('H', $out['figure']['labels']['H']);

        $range = ['type' => 'fill_blank', 'answer' => '34,64'] + ['prompt' => 'Uçuş uzaqlığını tapın: 20 m/s, 30°.'] + $q;
        $this->assertSame('calc', $checker->checkKinematics($range, $note)['meta']['verified']);
        $this->assertNull($note);

        // A drawing of another throw than the problem's is not checked against.
        $other = ['prompt' => 'Cisim üfüqə 45° bucaq altında 30 m/s sürətlə atılır. Maksimal hündürlüyü tapın.', 'figure' => FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 30])] + $q;
        $this->assertSame('10 m', $checker->checkKinematics($other, $note)['answer']);
    }

    public function test_the_shaded_distance_is_checked(): void
    {
        $checker = app(AnswerChecker::class);
        $q = [
            'type' => 'mcq',
            'prompt' => 'Qrafikə görə cismin 0–12 s ərzində getdiyi yolu tapın.',
            'options' => ['72 m', '96 m', '48 m', '60 m'],
            'answer' => '96 m',
            'figure' => FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [4, 8], [10, 8], [12, 0]], 'shade' => [0, 12]]),
        ];
        $this->assertSame('72 m', $checker->checkKinematics($q, $note)['answer']);
        $this->assertStringContainsString('acceleration 2 m/s²', Kinematics::describe($q['figure']));
        $this->assertStringContainsString('shaded area (0–12 s) is 72 m', Kinematics::describe($q['figure']));
    }

    public function test_values_are_read_off_a_graph_over_the_span_asked(): void
    {
        $s = FigureSpec::clean(['kind' => 'motion', 'graph' => 's', 'points' => [[0, 0], [2, 4], [4, 8], [6, 8]]]);
        $this->assertSame(2.0, Kinematics::graphValue($s, 'Cismin $0 \\text{ s}$-dən $2 \\text{ s}$-yə qədər olan zaman intervalında sürətini təyin edin.'));
        $this->assertSame(0.0, Kinematics::graphValue($s, 'Cismin 4–6 s aralığında sürəti nə qədərdir?'));
        // Over pieces of different slopes a speed is not one number.
        $this->assertNull(Kinematics::graphValue($s, 'Cismin 2–6 s aralığında sürəti nə qədərdir?'));
        $this->assertNull(Kinematics::graphValue($s, 'Cismin sürətini təyin edin.'));
        // One straight piece: its slope, span or not.
        $one = FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [5, 10]]]);
        $this->assertSame(2.0, Kinematics::graphValue($one, 'Qrafikə əsasən cismin təcilini hesablayın.'));

        $a = FigureSpec::clean(['kind' => 'motion', 'graph' => 'a', 'points' => [[0, 3], [4, 3]]]);
        $this->assertSame(12.0, Kinematics::graphValue($a, 'İlk 4 saniyə ərzində cismin sürətinin dəyişməsini müəyyənləşdirin.'));

        // Forward 4 s at up to 8 m/s, then back: the path counts both ways, the displacement does not.
        $v = FigureSpec::clean(['kind' => 'motion', 'graph' => 'v', 'points' => [[0, 0], [4, 8], [6, 0], [8, -8]]]);
        $this->assertSame(2.0, Kinematics::graphValue($v, '0–4 s ərzində cismin təcilini tapın.'));
        $this->assertSame(32.0, Kinematics::graphValue($v, '0–8 s ərzində cismin getdiyi yolu tapın.'));
        $this->assertSame(16.0, Kinematics::graphValue($v, '0–8 s ərzində cismin yerdəyişməsini tapın.'));
        $this->assertSame(24.0, Kinematics::graphValue($v, 'Найдите путь тела за первые 6 с.'));
    }

    public function test_more_throw_questions_are_checked(): void
    {
        $checker = app(AnswerChecker::class);
        $figure = FigureSpec::clean(['kind' => 'projectile', 'v0' => 20, 'angle' => 0, 'h0' => 80, 'at' => 4, 'show' => ['values' => true]]);
        $range = ['type' => 'mcq', 'prompt' => 'Cismin üfüqi istiqamətdə qət etdiyi məsafəni hesablayın.', 'options' => ['80 m', '40 m'], 'answer' => '40 m', 'figure' => $figure];
        $this->assertSame('80 m', $checker->checkKinematics($range, $note)['answer']);
        // The landing speed: the drawing stops writing it at the moment shown.
        $land = ['prompt' => 'Cismin yerə düşmə anındakı tam sürətini hesablayın.', 'options' => ['40 m/s', '45 m/s'], 'answer' => '45 m/s'] + $range;
        $out = $checker->checkKinematics($land, $note);
        $this->assertSame('calc', $out['meta']['verified']);
        $this->assertSame('v', $out['figure']['labels']['v']);
    }
}
