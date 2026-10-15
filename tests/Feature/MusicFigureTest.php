<?php

namespace Tests\Feature;

use App\Services\AnswerChecker;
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

    private function stave(array $tokens, int $key = 0, ?string $time = null): array
    {
        return FigureSpec::clean(['kind' => 'music', 'view' => 'stave', 'stave' => ['clef' => 'treble', 'key' => $key, 'time' => $time, 'items' => \App\Support\MusicMath::itemsFromTokens($tokens)]]);
    }

    private function check(array $q): array
    {
        return app(AnswerChecker::class)->checkMusic($q + ['meta' => []], $note);
    }

    public function test_a_notes_name_is_worked_out_from_the_stave(): void
    {
        $fig = $this->stave(['C4/q', 'D4/q', 'E4/q', 'F4/q', 'G4/q']);
        $q = ['type' => 'mcq', 'prompt' => 'Şəkildə verilmiş not sırasındakı beşinci notun adı nədir?', 'options' => ['Fa', 'Lya', 'Si', 'Sol'], 'figure' => $fig];
        $this->assertSame('music', $this->check($q + ['answer' => 'Sol'])['meta']['verified']);
        $this->assertSame('Do', $this->check(['type' => 'mcq', 'prompt' => 'Şəkildə verilmiş not hansıdır?', 'options' => ['Fa', 'Re', 'Mi', 'Do'], 'answer' => 'Re', 'figure' => $this->stave(['C4/q'])])['answer']);
        $fixed = $this->check($q + ['answer' => 'Fa']);
        $this->assertSame('Sol', $fixed['answer']);
        $this->assertTrue($fixed['meta']['key_fixed']);
        // The note marked "?" is the one asked; letters and accidentals read too.
        $marked = $this->stave(['G4/q', 'F#4/q:?']);
        $this->assertSame('F#', $this->check(['type' => 'mcq', 'prompt' => 'Hansı notdur?', 'options' => ['F', 'F#', 'G', 'Gb'], 'answer' => 'G', 'figure' => $marked])['answer']);
        $this->assertSame('Fa diyez', $this->check(['type' => 'mcq', 'prompt' => 'Hansı notdur?', 'options' => ['Fa', 'Fa diyez', 'Sol bemol', 'Sol'], 'answer' => 'Sol bemol', 'figure' => $marked])['answer']);
    }

    public function test_intervals_chords_keys_and_beats(): void
    {
        $iv = ['type' => 'mcq', 'prompt' => 'Aşağıdakı şəkildə verilmiş iki not arasındakı interval nədir?', 'options' => ['Kvinta', 'Kvarta', 'Tersiya', 'Sekunda'], 'figure' => $this->stave(['E4/q', 'A4/q'])];
        $this->assertSame('Kvarta', $this->check($iv + ['answer' => 'Kvinta'])['answer']);
        $q = ['type' => 'mcq', 'prompt' => 'Hansı intervaldır?', 'options' => ['Böyük tersiya', 'Kiçik tersiya', 'Xalis kvarta', 'Böyük sekunda'], 'figure' => $this->stave(['E4/q', 'G4/q'])];
        $this->assertSame('Kiçik tersiya', $this->check($q + ['answer' => 'Böyük tersiya'])['answer']);

        $chord = ['type' => 'mcq', 'prompt' => 'Verilmiş notlar hansı akkordu əmələ gətirir?', 'options' => ['F major akkordu', 'C major akkordu', 'C minor akkordu', 'G major akkordu'], 'figure' => $this->stave(['C4+E4+G4/h'])];
        $this->assertSame('C major akkordu', $this->check($chord + ['answer' => 'C minor akkordu'])['answer']);
        $this->assertSame('Lya minor', $this->check(['type' => 'mcq', 'prompt' => 'Hansı akkorddur?', 'options' => ['Do major', 'Lya minor', 'Lya major', 'Mi minor'], 'answer' => 'Do major', 'figure' => $this->stave(['A3/q', 'C4/q', 'E4/q'])])['answer']);
        // An inversion question has no chord kind in its options: left to the reviewer.
        $inv = ['type' => 'mcq', 'prompt' => 'Akkord hansı çevrilişdədir?', 'options' => ['Əsas vəziyyət', 'Birinci çevriliş', 'İkinci çevriliş'], 'answer' => 'İkinci çevriliş', 'figure' => $this->stave(['G3/q', 'C4/q', 'E4/q'])];
        $this->assertSame($inv['answer'], $this->check($inv)['answer']);
        $this->assertArrayNotHasKey('verified', $this->check($inv)['meta']);

        $key = ['type' => 'mcq', 'prompt' => 'Açar işarələrinə görə tonallıq hansıdır?', 'options' => ['Do major', 'Sol major', 'Re major', 'Fa major'], 'figure' => $this->stave(['G4/q'], 1)];
        $this->assertSame('Sol major', $this->check($key + ['answer' => 'Re major'])['answer']);
        // Sol major and Mi minor are the same signature: two right options, the question is replaced.
        $both = ['type' => 'mcq', 'prompt' => 'Tonallıq hansıdır?', 'options' => ['Sol major', 'Mi minor', 'Re major', 'Fa major'], 'answer' => 'Sol major', 'figure' => $this->stave(['G4/q'], 1)];
        $this->assertTrue($this->check($both)['meta']['stats_wrong']);

        $beats = ['type' => 'fill_blank', 'prompt' => 'Göstərilən dörddəbir notun müddəti ____ xaldır.', 'answer' => '2', 'figure' => $this->stave(['G4/q'], 0, '4/4')];
        $this->assertSame('1', $this->check($beats)['answer']);
        $this->assertSame('1.5', $this->check(['answer' => '1'] + ['figure' => $this->stave(['G4/q.'], 0, '4/4')] + $beats)['answer']);
    }

    public function test_piano_and_guitar_questions_go_by_sound(): void
    {
        $piano = FigureSpec::clean(['kind' => 'music', 'view' => 'piano', 'piano' => ['from' => 'C4', 'octaves' => 1, 'marked' => ['E4']]]);
        $this->assertSame('Mi', $this->check(['type' => 'mcq', 'prompt' => 'İşarələnmiş dil hansı notdur?', 'options' => ['Do', 'Re', 'Mi', 'Fa'], 'answer' => 'Re', 'figure' => $piano])['answer']);
        $chord = FigureSpec::clean(['kind' => 'music', 'view' => 'piano', 'piano' => ['from' => 'C4', 'octaves' => 1, 'marked' => ['D4', 'F4', 'A4']]]);
        $this->assertSame('Re minor', $this->check(['type' => 'mcq', 'prompt' => 'Hansı akkord işarələnib?', 'options' => ['Re major', 'Re minor', 'Fa major', 'Lya minor'], 'answer' => 'Fa major', 'figure' => $chord])['answer']);
        // A guitar's 5th string, 3rd fret is C.
        $gtr = FigureSpec::clean(['kind' => 'music', 'view' => 'guitar', 'guitar' => ['view' => 'box', 'start' => 0, 'frets' => 4, 'marks' => [['s' => 5, 'f' => 3]]]]);
        $this->assertSame('Do', $this->check(['type' => 'mcq', 'prompt' => 'Gitarada göstərilən yerdə hansı not səslənir?', 'options' => ['Do', 'Re', 'Si', 'Lya'], 'answer' => 'Si', 'figure' => $gtr])['answer']);
    }

    public function test_the_reviewer_reads_a_music_figure_as_words(): void
    {
        $d = \App\Support\MusicMath::describe($this->stave(['G4/q', 'B4/q', 'D5/h'], 1, '4/4'));
        $this->assertStringContainsString('Sol major / Mi minor', $d);
        $this->assertStringContainsString('1) sol (G4) quarter', $d);
    }

    public function test_notes_written_as_the_answer_are_graded_as_notes(): void
    {
        $q = new \App\Models\Question(['type' => 'fill_blank', 'answer' => 'C4+E4+G4', 'points' => 2, 'meta' => ['music_input' => 'stave']]);
        $this->assertSame(2.0, \App\Support\QuestionGrading::score($q, 'G4+C4+E4'));
        $this->assertSame(0.0, \App\Support\QuestionGrading::score($q, 'C4+E4+Ab4'));
        $this->assertSame(0.0, \App\Support\QuestionGrading::score($q, ''));
        $piano = new \App\Models\Question(['type' => 'fill_blank', 'answer' => 'C4 E4 G4', 'points' => 1, 'meta' => ['music_input' => 'piano']]);
        $this->assertSame(1.0, \App\Support\QuestionGrading::score($piano, 'G4 E4 C4'));
        // Without notes as the answer, the same text is a typed answer as before.
        $typed = new \App\Models\Question(['type' => 'fill_blank', 'answer' => 'Sol', 'points' => 1, 'meta' => []]);
        $this->assertSame(1.0, \App\Support\QuestionGrading::score($typed, 'sol'));
    }

    public function test_the_model_can_ask_for_notes_and_the_key_is_drawn(): void
    {
        $with = new \ReflectionMethod(OpenRouterService::class, 'withMusicInput');
        $fig = $this->stave(['C4/q', 'E4/q', '?']);
        $q = $with->invoke(null, ['type' => 'fill_blank', 'answer' => 'g4', 'figure' => $fig, 'meta' => ['accept' => ['sol']]], 'stave');
        $this->assertSame('G4', $q['answer']);
        $this->assertSame(['music_input' => 'stave'], $q['meta']);
        // Not a music figure of that view, or a key that is no notes: left as a typed blank.
        $this->assertArrayNotHasKey('music_input', $with->invoke(null, ['type' => 'fill_blank', 'answer' => 'Sol', 'figure' => $fig, 'meta' => []], 'stave')['meta']);
        $this->assertArrayNotHasKey('music_input', $with->invoke(null, ['type' => 'fill_blank', 'answer' => 'G4', 'figure' => $fig, 'meta' => []], 'piano')['meta'] ?? []);

        // The answer sheet's figure: the question's own, with the key's notes over it.
        $key = \App\Support\MusicMath::withAnswer($fig, 'stave', 'G4');
        $this->assertSame([['G4']], $key['extra']);
        $this->assertNull(\App\Support\MusicMath::withAnswer($fig, 'stave', 'nonsense'));
    }
}
