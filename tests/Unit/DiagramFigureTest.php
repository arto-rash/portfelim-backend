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
        $this->assertCount(22, Diagrams::all());
        $this->assertSame('Sol mədəcik', Diagrams::partName('heart', 'left_ventricle'));
        $this->assertSame('Аорта', Diagrams::partName('heart', 'aorta', 'ru'));
        $this->assertNull(Diagrams::partName('heart', 'wing'));
    }
}
