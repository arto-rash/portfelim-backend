<?php

namespace Tests\Unit;

use App\Services\OpenRouterService;
use App\Support\Diagrams;
use App\Support\FigureSpec;
use Tests\TestCase;

class DiagramFigureTest extends TestCase
{
    public function test_a_diagram_keeps_known_parts_only(): void
    {
        $f = FigureSpec::clean(['kind' => 'diagram', 'id' => 'heart', 'labels' => 'blanks', 'lang' => 'ru',
            'highlight' => ['septum'], 'numbered' => [['part' => 'aorta', 'n' => 1], ['part' => 'aorta', 'n' => 2], ['part' => 'liver', 'n' => 3], ['part' => 'septum', 'n' => 1], ['part' => 'left_ventricle', 'n' => '2']],
            'answers' => ['aorta' => 'Аорта', 'septum' => 'x', 'liver' => 'y']]);
        $this->assertSame([['part' => 'aorta', 'n' => 1], ['part' => 'left_ventricle', 'n' => 2]], $f['numbered']);
        $this->assertArrayNotHasKey('highlight', $f);
        $this->assertSame(['aorta' => 'Аорта'], $f['answers']);
        $this->assertSame(['blanks', 'ru'], [$f['labels'], $f['lang']]);

        $plain = FigureSpec::clean(['kind' => 'diagram', 'id' => 'eye', 'labels' => 'numbers', 'lang' => 'az', 'numbered' => []]);
        $this->assertSame(['v' => 1, 'kind' => 'diagram', 'id' => 'eye', 'numbered' => []], $plain);
        $this->assertNull(FigureSpec::clean(['kind' => 'diagram', 'id' => '../etc/passwd', 'numbered' => []]));
    }

    public function test_the_catalogue_names_parts(): void
    {
        $this->assertSame(['heart', 'eye', 'flower'], array_slice(array_keys(Diagrams::all()), 0, 3));
        $this->assertCount(44, Diagrams::all());
        $this->assertSame('Sol mədəcik', Diagrams::partName('heart', 'left_ventricle'));
        $this->assertSame('Аорта', Diagrams::partName('heart', 'aorta', 'ru'));
        $this->assertNull(Diagrams::partName('heart', 'wing'));
    }

    public function test_a_periodic_table_is_cleaned(): void
    {
        $f = FigureSpec::clean(['kind' => 'periodic', 'view' => 'full', 'groups' => 'roman', 'show' => ['mass' => true, 'colors' => 1, 'names' => true],
            'marks' => [['z' => 11, 'n' => 1], ['z' => 11, 'color' => 'red'], ['z' => 17, 'n' => 1, 'hidden' => true], ['z' => 200, 'color' => 'red'], ['z' => 26, 'color' => 'pink'], ['z' => 8, 'color' => 'blue']]]);
        $this->assertSame([['z' => 11, 'n' => 1], ['z' => 17, 'hidden' => true], ['z' => 8, 'color' => 'blue']], $f['marks']);
        $this->assertSame(['mass' => true, 'colors' => true], $f['show']);
        $this->assertSame('roman', $f['groups']);
        $this->assertArrayNotHasKey('view', $f);
        $this->assertSame(['v' => 1, 'kind' => 'periodic', 'view' => 'cell', 'z' => 6], FigureSpec::clean(['kind' => 'periodic', 'view' => 'cell', 'z' => 999]));
    }

    public function test_a_diagram_gives_its_matching_pairs(): void
    {
        $fig = FigureSpec::clean(['kind' => 'diagram', 'id' => 'heart', 'numbered' => [['part' => 'left_ventricle', 'n' => 2], ['part' => 'aorta', 'n' => 1]]]);
        $this->assertSame([['l' => '1', 'r' => 'Aorta'], ['l' => '2', 'r' => 'Sol mədəcik']], Diagrams::pairs($fig));
        $this->assertSame('Левый желудочек', Diagrams::pairs($fig + ['lang' => 'ru'])[1]['r']);
        $this->assertSame([], Diagrams::pairs(['kind' => 'diagram', 'id' => 'heart', 'numbered' => [['part' => 'aorta', 'n' => 1]]]));
        $this->assertSame([], Diagrams::pairs(['kind' => 'venn']));
    }

    public function test_the_model_draws_from_the_library(): void
    {
        $empty = ['id' => '', 'parts' => [], 'hide' => [], 'view' => '', 'z' => 0, 'charge' => 0];
        $heart = OpenRouterService::figureFrom(['kind' => 'diagram', 'science' => ['id' => 'heart', 'parts' => ['aorta', 'wing', 'left_ventricle'], 'view' => 'numbers'] + $empty]);
        $this->assertSame([['part' => 'aorta', 'n' => 1], ['part' => 'left_ventricle', 'n' => 3]], $heart['numbered']);
        $pt = OpenRouterService::figureFrom(['kind' => 'periodic', 'science' => ['parts' => ['Na', 'Xx', 'K'], 'hide' => ['Cl'], 'view' => 'full'] + $empty]);
        $this->assertSame([['z' => 11, 'n' => 1], ['z' => 19, 'n' => 3], ['z' => 17, 'hidden' => true]], $pt['marks']);
        $this->assertSame(['v' => 1, 'kind' => 'atom', 'z' => 26, 'charge' => 2], OpenRouterService::figureFrom(['kind' => 'atom', 'science' => ['z' => 26, 'charge' => 2, 'view' => 'shells'] + $empty]));
        $this->assertSame('ballstick', OpenRouterService::figureFrom(['kind' => 'molecule', 'science' => ['id' => 'c2h5oh', 'view' => 'ballstick'] + $empty])['view']);
        $this->assertNull(OpenRouterService::figureFrom(['kind' => 'molecule', 'science' => ['id' => 'unobtainium'] + $empty]));
        // Round trip: what the model is shown is what it gave.
        $this->assertSame(['aorta', 'left_ventricle'], OpenRouterService::figureForModel($heart)['science']['parts']);
        $this->assertSame(['parts' => ['Na', 'K'], 'hide' => ['Cl']], array_intersect_key(OpenRouterService::figureForModel($pt)['science'], ['parts' => 1, 'hide' => 1]));
        // Only biology and chemistry tests get the catalogue.
        $this->assertStringContainsString('heart (Heart): ', OpenRouterService::scienceRule(['subject' => 'Biologiya', 'topic' => 'Ürək']));
        $this->assertStringContainsString('c2h5oh', OpenRouterService::scienceRule(['subject' => 'Kimya', 'topic' => 'Spirtlər']));
        $this->assertSame('', OpenRouterService::scienceRule(['subject' => 'Tarix', 'topic' => 'Səfəvilər']));
    }

    public function test_a_diagram_question_never_gives_its_answer_away(): void
    {
        $m = new \ReflectionMethod(OpenRouterService::class, 'withDiagramMatch');
        $fig = FigureSpec::clean(['kind' => 'diagram', 'id' => 'heart', 'numbered' => [['part' => 'right_atrium', 'n' => 1], ['part' => 'aorta', 'n' => 2], ['part' => 'left_ventricle', 'n' => 3], ['part' => 'septum', 'n' => 4]]]);
        // "Which number is the right atrium?" – the numbers are dealt again, the answer follows the part.
        foreach (range(1, 8) as $_) {
            $q = $m->invoke(null, ['type' => 'mcq', 'prompt' => 'Sağ qulaqcığı göstərən rəqəm hansıdır?', 'options' => ['1', '2', '3', '4'], 'answer' => '1', 'figure' => $fig]);
            $at = array_values(array_filter($q['figure']['numbered'], fn ($x) => $x['part'] === 'right_atrium'))[0]['n'];
            $this->assertSame((string) $at, $q['answer']);
        }
        // Names shown on the figure that the question asks about become numbers.
        $named = $m->invoke(null, ['type' => 'mcq', 'prompt' => 'Hansı hissə qanı aortaya vurur?', 'options' => ['Sol mədəcik', 'Sağ qulaqcıq'], 'answer' => 'Sol mədəcik', 'figure' => $fig + ['labels' => 'names']]);
        $this->assertArrayNotHasKey('labels', $named['figure']);
        // A matching question on the diagram: naming its numbered parts.
        $match = $m->invoke(null, ['type' => 'matching', 'prompt' => 'Uyğunlaşdırın.', 'options' => [['l' => '1', 'r' => 'Aorta'], ['l' => '2', 'r' => 'x']], 'answer' => '', 'figure' => $fig]);
        $this->assertTrue($match['meta']['diagram_match']);
        $this->assertSame(['l' => '1', 'r' => 'Sağ qulaqcıq'], $match['options'][0]);
        // Parts with their functions: kept as the model wrote them.
        $functions = [['l' => 'Aorta', 'r' => 'Qanı bədənə aparır'], ['l' => 'Sağ qulaqcıq', 'r' => 'Venoz qanı qəbul edir']];
        $kept = $m->invoke(null, ['type' => 'matching', 'prompt' => 'Funksiyalarla uyğunlaşdırın.', 'options' => $functions, 'answer' => '', 'figure' => $fig]);
        $this->assertSame($functions, $kept['options']);
        $this->assertArrayNotHasKey('meta', $kept);
    }
}
