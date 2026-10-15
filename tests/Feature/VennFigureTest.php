<?php

namespace Tests\Feature;

use App\Services\OpenRouterService;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use App\Support\VennMath;
use Tests\TestCase;

class VennFigureTest extends TestCase
{
    private function two(array $more = []): array
    {
        return FigureSpec::clean(['kind' => 'venn', 'sets' => ['Qaraca qız', 'Hacı Kərim']] + $more);
    }

    public function test_a_venn_figure_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'venn', 'sets' => ['A', 'B', 'C', 'D'], 'shape' => 'circle', 'universe' => 'U',
            'regions' => ['a' => ['3'], 'abc' => ['7', ''], 'xyz' => ['no']], 'shade' => ['ab', 'ab', 'zz']]);
        $this->assertSame(['A', 'B', 'C'], $f['sets']);
        $this->assertSame('circle', $f['shape']);
        $this->assertSame(['a' => ['3'], 'abc' => ['7']], $f['regions']);
        $this->assertSame(['ab'], $f['shade']);
        $this->assertSame('U', $f['universe']);
        // Two sets have no third set's parts; ovals and no box are the defaults.
        $two = FigureSpec::clean(['kind' => 'venn', 'sets' => ['A', 'B'], 'regions' => ['c' => ['x'], 'ab' => ['y']]]);
        $this->assertSame(['sets' => ['A', 'B'], 'regions' => ['ab' => ['y']]], array_diff_key($two, ['v' => 1, 'kind' => 1]));
        $this->assertNull(FigureSpec::clean(['kind' => 'venn', 'sets' => ['A']]));
    }

    public function test_an_answer_written_into_the_parts_reads_as_words(): void
    {
        $f = $this->two();
        $answer = json_encode(['a' => "Kasıb\nDürüst", 'ab' => 'Kənddə yaşayır', 'zz' => 'ignored']);
        $this->assertSame("Yalnız Qaraca qız: Kasıb; Dürüst\nHəm Qaraca qız, həm Hacı Kərim: Kənddə yaşayır\nYalnız Hacı Kərim: —", VennMath::text($f, $answer));
        $this->assertSame("Yalnız Qaraca qız: Kasıb; Dürüst\nHəm Qaraca qız, həm Hacı Kərim: Kənddə yaşayır", VennMath::text($f, $answer, 'az', true));
        $this->assertSame('Только Qaraca qız', VennMath::regionName($f, 'a', 'ru'));
        $this->assertSame([], VennMath::parse('not json', $f));
        $drawn = VennMath::withAnswer($f, ['b' => ['Varlı']]);
        $this->assertSame(['b' => ['Varlı']], $drawn['regions']);
    }

    public function test_the_model_writes_a_comparison_part_by_part(): void
    {
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'venn';
        $model['venn'] = ['sets' => ['Bitki hüceyrəsi', 'Heyvan hüceyrəsi'], 'shape' => 'oval', 'regions' => [], 'shade' => [], 'universe' => ''];
        $figure = OpenRouterService::figureFrom($model);
        $this->assertSame(['Bitki hüceyrəsi', 'Heyvan hüceyrəsi'], $figure['sets']);
        $this->assertArrayNotHasKey('universe', $figure, '"" is no box');
        $this->assertSame($figure, OpenRouterService::figureFrom(OpenRouterService::figureForModel($figure)));

        $with = new \ReflectionMethod(OpenRouterService::class, 'withVennInput');
        $q = $with->invoke(null, ['type' => 'open', 'prompt' => 'Oxşar və fərqli cəhətləri yazın.', 'answer' => '', 'figure' => $figure, 'meta' => []],
            [['part' => 'a', 'items' => ['Hüceyrə divarı', 'Xloroplast']], ['part' => 'ab', 'items' => ['Nüvə']], ['part' => 'b', 'items' => ['Sentriol']]]);
        $this->assertTrue($q['meta']['venn_input']);
        $this->assertSame(['a' => ['Hüceyrə divarı', 'Xloroplast'], 'ab' => ['Nüvə'], 'b' => ['Sentriol']], $q['meta']['venn_key']);
        $this->assertStringContainsString('Yalnız Bitki hüceyrəsi: Hüceyrə divarı; Xloroplast', $q['answer']);
        // No key, or not an open question: left as it was.
        $this->assertArrayNotHasKey('venn_input', $with->invoke(null, ['type' => 'open', 'prompt' => 'x', 'answer' => 'y', 'figure' => $figure, 'meta' => []], [])['meta']);

        // Sets in maths: counts in the parts, a box, a shaded part.
        $maths = $model;
        $maths['venn'] = ['sets' => ['Çay', 'Qəhvə'], 'shape' => 'circle', 'regions' => [['part' => 'a', 'items' => ['12']], ['part' => 'ab', 'items' => ['5']]], 'shade' => ['ab'], 'universe' => 'Sinif (30)'];
        $m = OpenRouterService::figureFrom($maths);
        $this->assertSame(['a' => ['12'], 'ab' => ['5']], $m['regions']);
        $this->assertSame('Sinif (30)', $m['universe']);
    }

    public function test_comparisons_in_any_subject_and_sets_in_maths_draw_a_venn(): void
    {
        $this->assertSame(['kind' => 'venn', 'share' => 0.2], FigureIntent::for('Ədəbiyyat', 'Qaraca qız və Hacı Kərim: oxşar və fərqli cəhətlər'));
        $this->assertSame('venn', FigureIntent::for('Biologiya', 'Bitki və heyvan hüceyrəsinin müqayisəsi')['kind']);
        $this->assertSame('venn', FigureIntent::for('Литература', 'Сходства и различия героев')['kind']);
        $this->assertSame('venn', FigureIntent::for('Riyaziyyat', 'Çoxluqlar, kəsişmə və birləşmə')['kind']);
        $this->assertFalse(FigureIntent::forced(['kind' => 'venn', 'share' => 0.2]), 'never pushed: one or two where they fit');
        $this->assertSame('none', FigureIntent::for('Ədəbiyyat', 'Qaraca qız')['kind']);
    }
}
