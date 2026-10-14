<?php

namespace Tests\Unit;

use App\Support\MusicMath;
use PHPUnit\Framework\TestCase;

/** The twin of frontend lib/figures/musicMath.test.ts: both sides must agree. */
class MusicMathTest extends TestCase
{
    private function p(string $s): array
    {
        return MusicMath::parse($s);
    }

    public function test_pitches_read_write_and_count(): void
    {
        $this->assertSame(['step' => 3, 'alter' => 1, 'octave' => 4], $this->p('F#4'));
        $this->assertSame('Bb3', MusicMath::normalize('bb3'));
        $this->assertSame('C#5', MusicMath::normalize('C♯5'));
        $this->assertNull(MusicMath::normalize('H4'));
        $this->assertNull(MusicMath::normalize('C9'));
        $this->assertSame(60, MusicMath::midi($this->p('C4')));
        $this->assertSame(59, MusicMath::midi($this->p('Cb4')));
        $this->assertSame('C#4', MusicMath::format(MusicMath::ofMidi(61)));
    }

    public function test_names_in_three_languages(): void
    {
        $this->assertSame('sol', MusicMath::name($this->p('G4')));
        $this->assertSame('lya', MusicMath::name($this->p('A4')));
        $this->assertSame('si bemol', MusicMath::name($this->p('Bb3')));
        $this->assertSame('fa♯', MusicMath::name($this->p('F#4'), 'solfege', 'az', true));
        $this->assertSame('соль', MusicMath::name($this->p('G4'), 'solfege', 'ru'));
        $this->assertSame('B flat', MusicMath::name($this->p('Bb3'), 'letters', 'en'));
    }

    public function test_intervals_triads_and_keys(): void
    {
        $iv = fn ($a, $b) => MusicMath::intervalName(MusicMath::interval($this->p($a), $this->p($b)));
        $this->assertSame('böyük tersiya', $iv('C4', 'E4'));
        $this->assertSame('kiçik tersiya', $iv('E4', 'G4'));
        $this->assertSame('xalis kvinta', $iv('G4', 'C4'));
        $this->assertSame('artırılmış kvarta', $iv('F4', 'B4'));
        $this->assertSame('azaldılmış kvinta', $iv('B3', 'F4'));
        $this->assertSame('xalis oktava', $iv('C4', 'C5'));
        $this->assertSame('major', MusicMath::triad(array_map([$this, 'p'], ['E4', 'G4', 'C5']))['quality']);
        $this->assertSame('minor', MusicMath::triad(array_map([$this, 'p'], ['A3', 'C4', 'E4']))['quality']);
        $this->assertSame('diminished', MusicMath::triad(array_map([$this, 'p'], ['B3', 'D4', 'F4']))['quality']);
        $this->assertNull(MusicMath::triad(array_map([$this, 'p'], ['C4', 'D4', 'G4'])));
        $this->assertSame('Sol major', MusicMath::keyName(MusicMath::keyOf(1)['major'], 'major'));
        $this->assertSame('Mi minor', MusicMath::keyName(MusicMath::keyOf(1)['minor'], 'minor'));
        $this->assertSame('Mi bemol major', MusicMath::keyName(MusicMath::keyOf(-3)['major'], 'major'));
        $this->assertSame('Fa diyez major', MusicMath::keyName(MusicMath::keyOf(6)['major'], 'major'));
    }

    public function test_beats_in_a_bar(): void
    {
        $this->assertSame(3.0, MusicMath::barQuarters('6/8'));
        $this->assertSame([4.0, 1.0], MusicMath::barLengths([
            ['t' => 'note', 'p' => ['C4'], 'd' => 'h', 'dot' => true], ['t' => 'note', 'p' => ['D4'], 'd' => 'q'], ['t' => 'bar'],
            ['t' => 'note', 'p' => ['E4'], 'd' => 'e'], ['t' => 'rest', 'd' => 'e'],
        ]));
    }

    public function test_answers_written_as_notes(): void
    {
        $this->assertSame('G4 C5+E5', MusicMath::canonicalAnswer('stave', 'g4  c5+e5'));
        $this->assertNull(MusicMath::canonicalAnswer('stave', 'G4 X9'));
        $this->assertTrue(MusicMath::same('stave', 'C4+E4+G4', 'G4+C4+E4'));
        $this->assertFalse(MusicMath::same('stave', 'F#4', 'Gb4'));
        $this->assertFalse(MusicMath::same('stave', 'C4 D4', 'D4 C4'));
        $this->assertTrue(MusicMath::same('piano', 'Gb4 C4', 'C4 F#4'));
        $this->assertFalse(MusicMath::same('piano', 'C4 E4', 'C4 E4 G4'));
        $this->assertTrue(MusicMath::same('guitar', '6:3 5:2', '5:2 6:3'));
        $this->assertTrue(MusicMath::same('guitar', '3:4', '2:0'));
        $this->assertFalse(MusicMath::same('guitar', '3:4', '2:1'));
        $this->assertFalse(MusicMath::same('stave', '', 'C4'));
        $this->assertSame('Sol (G4)', MusicMath::answerLabel('stave', 'G4'));
        $this->assertSame('6 sim – 3 lad', MusicMath::answerLabel('guitar', '6:3'));
    }

    public function test_the_models_note_tokens_round_trip(): void
    {
        $items = MusicMath::itemsFromTokens(['G4/q', 'c4+e4+g4/h', 'D5/q.', 'A4/q:?', 'r/e', '|', '?', 'nonsense', 'X4/q']);
        $this->assertSame([
            ['t' => 'note', 'p' => ['G4'], 'd' => 'q'],
            ['t' => 'note', 'p' => ['C4', 'E4', 'G4'], 'd' => 'h'],
            ['t' => 'note', 'p' => ['D5'], 'd' => 'q', 'dot' => true],
            ['t' => 'note', 'p' => ['A4'], 'd' => 'q', 'label' => '?'],
            ['t' => 'rest', 'd' => 'e'],
            ['t' => 'bar'],
            ['t' => 'slot'],
        ], $items);
        $this->assertSame(['G4/q', 'C4+E4+G4/h', 'D5/q.', 'A4/q:?', 'r/e', '|', '?'], MusicMath::tokensFromItems($items));
    }

    public function test_a_figure_never_names_what_its_question_asks(): void
    {
        $piano = ['kind' => 'music', 'view' => 'piano', 'piano' => ['from' => 'C4', 'octaves' => 1, 'marked' => ['C4'], 'labels' => 'marked']];
        $this->assertArrayNotHasKey('labels', MusicMath::hideAnswer($piano, 'Klaviaturada işarələnmiş dil hansı notu göstərir?')['piano']);
        $this->assertArrayNotHasKey('labels', MusicMath::hideAnswer($piano, 'Какая нота отмечена?')['piano']);
        // A question that does not ask the name keeps the names.
        $this->assertSame('marked', MusicMath::hideAnswer($piano, 'Neçə dil işarələnib?')['piano']['labels']);

        $stave = ['kind' => 'music', 'view' => 'stave', 'stave' => ['clef' => 'treble', 'key' => 0, 'labels' => 'all', 'items' => [
            ['t' => 'note', 'p' => ['G4'], 'd' => 'q', 'label' => 'sol'],
            ['t' => 'note', 'p' => ['A4'], 'd' => 'q', 'label' => '?'],
            ['t' => 'note', 'p' => ['B4'], 'd' => 'q', 'label' => '2'],
            ['t' => 'note', 'p' => ['C5'], 'd' => 'q', 'label' => 'C'],
        ]]];
        $hidden = MusicMath::hideAnswer($stave, 'İkinci notun adı nədir?')['stave'];
        $this->assertArrayNotHasKey('labels', $hidden);
        $this->assertSame([null, '?', '2', null], array_map(fn ($it) => $it['label'] ?? null, $hidden['items']));
    }
}
