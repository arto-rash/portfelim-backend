<?php

namespace Tests\Feature;

use App\Services\OpenRouterService;
use App\Support\FigureIntent;
use App\Support\FigureSpec;
use Tests\TestCase;

class MusicFigureTest extends TestCase
{
    public function test_a_stave_is_cleaned_and_respelled(): void
    {
        $f = FigureSpec::clean(['kind' => 'music', 'view' => 'stave', 'stave' => ['clef' => 'bass', 'key' => 9, 'time' => '5/4', 'labels' => 'all', 'items' => [
            ['t' => 'note', 'p' => ['g4', 'X9', 'C4', 'C4'], 'd' => 'q', 'dot' => 1, 'label' => '?  '],
            ['t' => 'note', 'p' => ['C9'], 'd' => 'q'], // out of reach
            ['t' => 'note', 'p' => ['E4'], 'd' => 'z'], // no such value
            ['t' => 'rest', 'd' => 'h'],
            ['t' => 'bar'],
            ['t' => 'slot'],
            ['t' => 'drum'],
        ]]]);
        $this->assertSame('music', $f['kind']);
        $this->assertSame(['clef' => 'bass', 'key' => 7, 'items' => [
            ['t' => 'note', 'p' => ['G4', 'C4'], 'd' => 'q', 'dot' => true, 'label' => '?'],
            ['t' => 'rest', 'd' => 'h'],
            ['t' => 'bar'],
            ['t' => 'slot'],
        ], 'labels' => 'all'], $f['stave']);
    }

    public function test_piano_and_guitar_keep_only_what_reads(): void
    {
        $p = FigureSpec::clean(['kind' => 'music', 'view' => 'piano', 'piano' => ['from' => 'c#4', 'octaves' => 9, 'marked' => ['C4', 'e4', 'nope', 'C4'], 'labels' => 'marked']]);
        $this->assertSame(['from' => 'C4', 'octaves' => 3, 'marked' => ['C4', 'E4'], 'labels' => 'marked'], $p['piano']);

        $g = FigureSpec::clean(['kind' => 'music', 'view' => 'guitar', 'guitar' => ['view' => 'box', 'start' => 0, 'frets' => 40, 'marks' => [['s' => 5, 'f' => 3, 'label' => '3'], ['s' => 9, 'f' => 2], ['s' => 4, 'f' => 0]], 'open' => [3, 1, 3, 8], 'muted' => [6], 'barre' => ['f' => 1, 'from' => 6, 'to' => 1]]]);
        $this->assertSame(['view' => 'box', 'start' => 0, 'frets' => 12, 'marks' => [['s' => 5, 'f' => 3, 'label' => '3']], 'open' => [3, 1], 'muted' => [6], 'barre' => ['f' => 1, 'from' => 6, 'to' => 1]], $g['guitar']);

        // A view with nothing to draw on is no figure.
        $this->assertNull(FigureSpec::clean(['kind' => 'music', 'view' => 'piano']));
        $this->assertNull(FigureSpec::clean(['kind' => 'music', 'view' => 'drums', 'stave' => ['items' => []]]));
    }

    public function test_the_models_music_figure_round_trips(): void
    {
        $model = OpenRouterService::figureForModel(null);
        $model['kind'] = 'music';
        $model['music'] = array_merge($model['music'], ['view' => 'stave', 'clef' => 'treble', 'key' => 1, 'time' => '3/4', 'notes' => ['G4/q', 'B4/q', 'D5/q', '|', '?']]);
        $stored = OpenRouterService::figureFrom($model);
        $this->assertSame(['clef' => 'treble', 'key' => 1, 'time' => '3/4', 'items' => [
            ['t' => 'note', 'p' => ['G4'], 'd' => 'q'], ['t' => 'note', 'p' => ['B4'], 'd' => 'q'], ['t' => 'note', 'p' => ['D5'], 'd' => 'q'], ['t' => 'bar'], ['t' => 'slot'],
        ]], $stored['stave']);
        // Back to the model and in again: the same figure.
        $this->assertSame($stored, OpenRouterService::figureFrom(OpenRouterService::figureForModel($stored)));

        $g = $model;
        $g['music'] = array_merge($model['music'], ['view' => 'guitar', 'guitar_view' => 'box', 'guitar_frets' => 4, 'guitar_marks' => ['5:3:3', '4:2:2', '2:1:1', 'x'], 'guitar_open' => [3, 1], 'guitar_muted' => [6]]);
        $gs = OpenRouterService::figureFrom($g);
        $this->assertSame([['s' => 5, 'f' => 3, 'label' => '3'], ['s' => 4, 'f' => 2, 'label' => '2'], ['s' => 2, 'f' => 1, 'label' => '1']], $gs['guitar']['marks']);
        $this->assertSame($gs, OpenRouterService::figureFrom(OpenRouterService::figureForModel($gs)));

        $none = $model;
        $none['music']['view'] = 'none';
        $this->assertNull(OpenRouterService::figureFrom($none));

        // A stave with no notes on it (the notes only in the question's words) is no figure.
        $empty = $model;
        $empty['music']['notes'] = ['|'];
        $this->assertNull(OpenRouterService::figureFrom($empty));
    }

    public function test_a_music_test_draws_its_notes(): void
    {
        $this->assertSame(['kind' => 'music', 'share' => 0.6], FigureIntent::for('Musiqi', 'İntervallar'));
        $this->assertSame('music', FigureIntent::for('Музыка', 'Аккорды')['kind']);
        $this->assertSame('music', FigureIntent::for('Music', '')['kind'], 'a music test with no topic yet still shows notes');
        $this->assertSame('figures', FigureIntent::hint('Musiqi', 'Notlar'));
        // "Not", "key" and "rest" outside a music test draw nothing musical.
        $this->assertNotSame('music', FigureIntent::for('Riyaziyyat', 'Notlar və açarlar')['kind']);
        $this->assertNull(FigureIntent::misfit(['kind' => 'music', 'view' => 'stave'], 'Hansı notdur?', FigureIntent::NONE));
        $this->assertNotNull(FigureIntent::misfit(['kind' => 'music', 'view' => 'stave'], 'Paytaxt hansı şəhərdir?', FigureIntent::NONE));
    }
}
