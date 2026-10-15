<?php

namespace Tests\Unit;

use App\Services\AnswerChecker;
use App\Support\FigureSpec;
use App\Support\VennMath;
use Tests\TestCase;

class VennCountTest extends TestCase
{
    private function sports(): array
    {
        // 30 students: 10 only football, 5 both, 8 only volleyball, 7 neither.
        return FigureSpec::clean(['kind' => 'venn', 'sets' => ['Futbol', 'Voleybol'], 'shape' => 'circle', 'universe' => '30 şagird',
            'regions' => ['a' => ['10'], 'ab' => ['5'], 'b' => ['8'], 'none' => ['7']]]);
    }

    public function test_counts_are_read_off_the_numbers(): void
    {
        $f = $this->sports();
        $this->assertSame(10.0, VennMath::count($f, 'Yalnız futbol oynayan şagirdlər neçə nəfərdir?'));
        $this->assertSame(5.0, VennMath::count($f, 'Hər iki idman növü ilə məşğul olanlar neçə nəfərdir?'));
        $this->assertSame(7.0, VennMath::count($f, 'Heç biri ilə məşğul olmayanlar neçə nəfərdir?'));
        $this->assertSame(15.0, VennMath::count($f, 'Cəmi neçə şagird futbol oynayır?'));
        $this->assertSame(23.0, VennMath::count($f, 'Ən azı bir idman növü ilə məşğul olanlar neçədir?'));
        $this->assertSame(30.0, VennMath::count($f, 'Sinifdə cəmi neçə şagird var?'));
        $ru = ['sets' => ['Футбол', 'Волейбол']] + $f;
        $this->assertSame(8.0, VennMath::count($ru, 'Сколько учеников играют только в волейбол?'));
        $this->assertSame(5.0, VennMath::count($f, 'How many students play both?'));
    }

    public function test_what_it_cannot_read_for_sure_is_left_alone(): void
    {
        $f = $this->sports();
        $this->assertNull(VennMath::count($f, 'Futbol və voleybolun fərqləri nədir?'));
        $this->assertNull(VennMath::count($f, 'Yalnız idmanla məşğul olanlar?')); // "only" with no set named
        // The unknown the student finds is not drawn as a number.
        $x = FigureSpec::clean(['kind' => 'venn', 'sets' => ['A', 'B'], 'regions' => ['a' => ['x'], 'ab' => ['4'], 'b' => ['6']]]);
        $this->assertNull(VennMath::count($x, 'Yalnız A çoxluğunda neçə element var?'));
    }

    public function test_a_wrong_key_is_moved_and_a_right_one_verified(): void
    {
        $checker = app(AnswerChecker::class);
        $q = ['type' => 'mcq', 'prompt' => 'Yalnız futbol oynayan şagirdlər neçə nəfərdir?', 'figure' => $this->sports(), 'options' => ['5', '10', '15', '23'], 'answer' => '15'];
        $fixed = $checker->checkVennCount($q, $note);
        $this->assertSame('10', $fixed['answer']);
        $this->assertNotNull($note);
        $ok = $checker->checkVennCount(['answer' => '10'] + $q, $note);
        $this->assertSame('calc', $ok['meta']['verified']);
        $this->assertNull($note);
    }
}
