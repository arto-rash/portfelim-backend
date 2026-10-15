<?php

namespace Tests\Unit;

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
}
