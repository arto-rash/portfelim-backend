<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * Music facts, the twin of frontend lib/figures/musicMath.ts: pitches
 * ("G4", "F#5", "Bb3"), their names (solfège or letters, az/ru/en),
 * intervals, triads, key signatures, beats in a bar, and answers written as
 * notes. Used to clean music figures, grade notes a student writes, and check
 * the answer keys the AI writes.
 */
final class MusicMath
{
    private const LETTERS = ['C', 'D', 'E', 'F', 'G', 'A', 'B'];

    private const SEMITONE = [0, 2, 4, 5, 7, 9, 11];

    public const DURATIONS = ['w', 'h', 'q', 'e', 's'];

    public const TIMES = ['2/4', '3/4', '4/4', '6/8', 'C'];

    /** Standard guitar tuning, string 1 (high E) to string 6 (low E), as MIDI numbers. */
    public const GUITAR_TUNING = [64, 59, 55, 50, 45, 40];

    private const SOLFEGE = [
        'az' => ['do', 're', 'mi', 'fa', 'sol', 'lya', 'si'],
        'ru' => ['до', 'ре', 'ми', 'фа', 'соль', 'ля', 'си'],
        'en' => ['do', 're', 'mi', 'fa', 'sol', 'la', 'ti'],
    ];

    private const ALTER_WORD = [
        'az' => [-2 => 'dubl-bemol', -1 => 'bemol', 1 => 'diyez', 2 => 'dubl-diyez'],
        'ru' => [-2 => 'дубль-бемоль', -1 => 'бемоль', 1 => 'диез', 2 => 'дубль-диез'],
        'en' => [-2 => 'double flat', -1 => 'flat', 1 => 'sharp', 2 => 'double sharp'],
    ];

    private const INTERVAL_NAMES = [
        'az' => ['prima', 'sekunda', 'tersiya', 'kvarta', 'kvinta', 'seksta', 'septima', 'oktava'],
        'ru' => ['прима', 'секунда', 'терция', 'кварта', 'квинта', 'секста', 'септима', 'октава'],
        'en' => ['unison', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'octave'],
    ];

    private const QUALITY_NAMES = [
        'az' => ['P' => 'xalis', 'M' => 'böyük', 'm' => 'kiçik', 'A' => 'artırılmış', 'd' => 'azaldılmış'],
        'ru' => ['P' => 'чистая', 'M' => 'большая', 'm' => 'малая', 'A' => 'увеличенная', 'd' => 'уменьшенная'],
        'en' => ['P' => 'perfect', 'M' => 'major', 'm' => 'minor', 'A' => 'augmented', 'd' => 'diminished'],
    ];

    private const TRIAD_NAMES = [
        'az' => ['major' => 'major üçsəsi', 'minor' => 'minor üçsəsi', 'augmented' => 'artırılmış üçsəs', 'diminished' => 'azaldılmış üçsəs'],
        'ru' => ['major' => 'мажорное трезвучие', 'minor' => 'минорное трезвучие', 'augmented' => 'увеличенное трезвучие', 'diminished' => 'уменьшенное трезвучие'],
        'en' => ['major' => 'major triad', 'minor' => 'minor triad', 'augmented' => 'augmented triad', 'diminished' => 'diminished triad'],
    ];

    /** The order sharps are written in (F C G D A E B), and flats (B E A D G C F), as steps. */
    private const SHARP_ORDER = [3, 0, 4, 1, 5, 2, 6];

    private const FLAT_ORDER = [6, 2, 5, 1, 4, 0, 3];

    // ── Pitches ──────────────────────────────────────────────────────────

    /** @return array{step:int, alter:int, octave:int}|null */
    public static function parse(mixed $text): ?array
    {
        if (! is_string($text) || ! preg_match('/^\s*([A-Ga-g])(##|#|x|bb|b|♯♯|♯|♭♭|♭)?(-?\d)\s*$/u', $text, $m)) {
            return null;
        }
        $alter = ['' => 0, '#' => 1, '♯' => 1, '##' => 2, 'x' => 2, '♯♯' => 2, 'b' => -1, '♭' => -1, 'bb' => -2, '♭♭' => -2][$m[2] ?? ''] ?? 0;
        $octave = (int) $m[3];
        if ($octave < 0 || $octave > 8) {
            return null;
        }

        return ['step' => array_search(strtoupper($m[1]), self::LETTERS, true), 'alter' => $alter, 'octave' => $octave];
    }

    /** @param array{step:int, alter:int, octave:int} $p */
    public static function format(array $p): string
    {
        return self::LETTERS[$p['step']].[-2 => 'bb', -1 => 'b', 0 => '', 1 => '#', 2 => 'x'][$p['alter']].$p['octave'];
    }

    /** "f#4" → "F#4"; null when it is not a pitch. */
    public static function normalize(mixed $text): ?string
    {
        $p = self::parse($text);

        return $p ? self::format($p) : null;
    }

    /** @param array{step:int, alter:int, octave:int} $p */
    public static function midi(array $p): int
    {
        return 12 * ($p['octave'] + 1) + self::SEMITONE[$p['step']] + $p['alter'];
    }

    /** @param array{step:int, alter:int, octave:int} $p */
    public static function diatonic(array $p): int
    {
        return $p['octave'] * 7 + $p['step'];
    }

    /** @return array{step:int, alter:int, octave:int} the key a MIDI number is, spelled with sharps */
    public static function ofMidi(int $n): array
    {
        $pc = (($n % 12) + 12) % 12;
        $step = [0, 0, 1, 1, 2, 3, 3, 4, 4, 5, 5, 6][$pc];

        return ['step' => $step, 'alter' => $pc - self::SEMITONE[$step], 'octave' => intdiv($n, 12) - 1];
    }

    /**
     * A note's name: "sol", "fa diyez" (long) or "fa♯" (short); letters on request.
     *
     * @param  array{step:int, alter:int, octave:int}  $p
     */
    public static function name(array $p, string $names = 'solfege', string $lang = 'az', bool $short = false): string
    {
        $lang = isset(self::SOLFEGE[$lang]) ? $lang : 'az';
        $base = $names === 'letters' ? self::LETTERS[$p['step']] : self::SOLFEGE[$lang][$p['step']];
        if ($p['alter'] === 0) {
            return $base;
        }

        return $short ? $base.[-2 => '𝄫', -1 => '♭', 1 => '♯', 2 => '𝄪'][$p['alter']] : $base.' '.self::ALTER_WORD[$lang][$p['alter']];
    }

    // ── Intervals and triads ─────────────────────────────────────────────

    /**
     * @param  array{step:int, alter:int, octave:int}  $a
     * @param  array{step:int, alter:int, octave:int}  $b
     * @return array{number:int, quality:string, semitones:int}|null
     */
    public static function interval(array $a, array $b): ?array
    {
        [$lo, $hi] = [$a, $b];
        if (self::diatonic($b) < self::diatonic($a) || (self::diatonic($b) === self::diatonic($a) && self::midi($b) < self::midi($a))) {
            [$lo, $hi] = [$b, $a];
        }
        $steps = self::diatonic($hi) - self::diatonic($lo);
        $semitones = self::midi($hi) - self::midi($lo);
        $simple = $steps % 7;
        $diff = $semitones - (self::SEMITONE[$simple] + 12 * intdiv($steps, 7));
        $quality = in_array($simple, [0, 3, 4], true)
            ? ([-1 => 'd', 0 => 'P', 1 => 'A'][$diff] ?? null)
            : ([-2 => 'd', -1 => 'm', 0 => 'M', 1 => 'A'][$diff] ?? null);

        return $quality === null ? null : ['number' => $steps + 1, 'quality' => $quality, 'semitones' => $semitones];
    }

    /** @param array{number:int, quality:string} $iv */
    public static function intervalName(array $iv, string $lang = 'az'): ?string
    {
        $lang = isset(self::INTERVAL_NAMES[$lang]) ? $lang : 'az';

        return $iv['number'] > 8 ? null : self::QUALITY_NAMES[$lang][$iv['quality']].' '.self::INTERVAL_NAMES[$lang][$iv['number'] - 1];
    }

    /**
     * @param  list<array{step:int, alter:int, octave:int}>  $pitches
     * @return array{root: array{step:int, alter:int, octave:int}, quality: string}|null
     */
    public static function triad(array $pitches): ?array
    {
        if (count($pitches) !== 3) {
            return null;
        }
        foreach ($pitches as $r => $root) {
            $rel = [];
            foreach ($pitches as $i => $p) {
                if ($i !== $r) {
                    $rel[] = [(((self::diatonic($p) - self::diatonic($root)) % 7) + 7) % 7, (((self::midi($p) - self::midi($root)) % 12) + 12) % 12];
                }
            }
            $third = array_values(array_filter($rel, fn ($x) => $x[0] === 2))[0] ?? null;
            $fifth = array_values(array_filter($rel, fn ($x) => $x[0] === 4))[0] ?? null;
            if ($third === null || $fifth === null) {
                continue;
            }
            $quality = ['4,7' => 'major', '3,7' => 'minor', '4,8' => 'augmented', '3,6' => 'diminished'][$third[1].','.$fifth[1]] ?? null;
            if ($quality !== null) {
                return ['root' => $root, 'quality' => $quality];
            }
        }

        return null;
    }

    public static function triadName(string $quality, string $lang = 'az'): string
    {
        return (self::TRIAD_NAMES[$lang] ?? self::TRIAD_NAMES['az'])[$quality];
    }

    // ── Keys ─────────────────────────────────────────────────────────────

    /** @return list<int> how a key signature (−7 flats … +7 sharps) alters each step */
    public static function keyAlters(int $key): array
    {
        $alters = array_fill(0, 7, 0);
        $n = max(-7, min(7, $key));
        foreach (array_slice($n > 0 ? self::SHARP_ORDER : self::FLAT_ORDER, 0, abs($n)) as $s) {
            $alters[$s] = $n > 0 ? 1 : -1;
        }

        return $alters;
    }

    /** @return array{major: array{step:int, alter:int, octave:int}, minor: array{step:int, alter:int, octave:int}} */
    public static function keyOf(int $key): array
    {
        $n = max(-7, min(7, $key));
        $step = ((($n * 4) % 7) + 7) % 7;
        $alters = self::keyAlters($n);
        $mstep = ($step + 5) % 7;

        return ['major' => ['step' => $step, 'alter' => $alters[$step], 'octave' => 4], 'minor' => ['step' => $mstep, 'alter' => $alters[$mstep], 'octave' => 4]];
    }

    /** "Sol major", "Mi minor". @param array{step:int, alter:int, octave:int} $tonic */
    public static function keyName(array $tonic, string $mode, string $names = 'solfege', string $lang = 'az'): string
    {
        $word = ['az' => ['major' => 'major', 'minor' => 'minor'], 'ru' => ['major' => 'мажор', 'minor' => 'минор'], 'en' => ['major' => 'major', 'minor' => 'minor']][$lang] ?? ['major' => 'major', 'minor' => 'minor'];

        return self::upperFirst(self::name($tonic, $names, $lang)).' '.$word[$mode];
    }

    // ── Rhythm ───────────────────────────────────────────────────────────

    public static function quarters(string $d, bool $dot = false): float
    {
        return ['w' => 4, 'h' => 2, 'q' => 1, 'e' => 0.5, 's' => 0.25][$d] * ($dot ? 1.5 : 1);
    }

    public static function barQuarters(?string $time): ?float
    {
        if ($time === null || ! in_array($time, self::TIMES, true)) {
            return null;
        }
        if ($time === 'C') {
            return 4.0;
        }
        [$n, $d] = array_map('intval', explode('/', $time));

        return $n * 4 / $d;
    }

    /** @param list<array<string, mixed>> $items @return list<float> each bar's length in quarter notes */
    public static function barLengths(array $items): array
    {
        $out = [];
        $sum = 0.0;
        $open = false;
        foreach ($items as $it) {
            $t = $it['t'] ?? null;
            if ($t === 'bar') {
                $out[] = $sum;
                $sum = 0.0;
                $open = false;
            } elseif (($t === 'note' || $t === 'rest') && in_array($it['d'] ?? null, self::DURATIONS, true)) {
                $sum += self::quarters($it['d'], ! empty($it['dot']));
                $open = true;
            }
        }
        if ($open) {
            $out[] = $sum;
        }

        return $out;
    }

    // ── Answers written as notes ─────────────────────────────────────────

    public const INPUTS = ['stave', 'piano', 'guitar'];

    /** @return list<list<string>>|null "G4 C5+E5" → [["G4"], ["C5","E5"]]; "6:3 5:2" → [["6:3"],["5:2"]] */
    public static function parseAnswer(string $mode, mixed $text): ?array
    {
        if (! is_string($text)) {
            return null;
        }
        $tokens = preg_split('/[\s,]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return null;
        }
        $out = [];
        foreach ($tokens as $t) {
            if ($mode === 'guitar') {
                if (! preg_match('/^([1-6]):(\d{1,2})$/', $t, $m) || (int) $m[2] > 24) {
                    return null;
                }
                $out[] = [$m[1].':'.(int) $m[2]];

                continue;
            }
            $chord = array_map([self::class, 'normalize'], explode('+', $t));
            if (in_array(null, $chord, true)) {
                return null;
            }
            $out[] = $chord;
        }

        return $out;
    }

    /** The answer in its standard spelling, or null when it does not read. */
    public static function canonicalAnswer(string $mode, mixed $text): ?string
    {
        $parsed = self::parseAnswer($mode, $text);

        return $parsed === null ? null : implode(' ', array_map(fn ($c) => implode('+', $c), $parsed));
    }

    /**
     * Whether notes a student wrote are the key's: on a stave the spelling and
     * the order count (a chord's notes in any order); on a piano the keys, in
     * any order; on a guitar the same places, or the same notes sounding.
     */
    public static function same(string $mode, mixed $given, mixed $key): bool
    {
        $a = self::parseAnswer($mode, $given);
        $b = self::parseAnswer($mode, $key);
        if ($a === null || $b === null) {
            return false;
        }
        if ($mode === 'stave') {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $chord) {
                $x = $chord;
                $y = $b[$i];
                sort($x);
                sort($y);
                if ($x !== $y) {
                    return false;
                }
            }

            return true;
        }
        if ($mode === 'piano') {
            $keys = function (array $x) {
                $m = array_values(array_unique(array_map(fn ($p) => self::midi(self::parse($p)), array_merge(...$x))));
                sort($m);

                return $m;
            };

            return $keys($a) === $keys($b);
        }
        $places = function (array $x) {
            $p = array_values(array_unique(array_merge(...$x)));
            sort($p);

            return $p;
        };
        if ($places($a) === $places($b)) {
            return true;
        }
        $sounds = function (array $x) {
            $m = array_map(function ($sf) {
                [$s, $f] = array_map('intval', explode(':', $sf));

                return self::GUITAR_TUNING[$s - 1] + $f;
            }, array_merge(...$x));
            sort($m);

            return $m;
        };

        return $sounds($a) === $sounds($b);
    }

    /** "Sol (G4)", "do, mi, sol", "6 sim – 3 lad". */
    public static function answerLabel(string $mode, mixed $text, string $names = 'solfege', string $lang = 'az'): string
    {
        $parsed = self::parseAnswer($mode, $text);
        if ($parsed === null) {
            return is_string($text) ? $text : '';
        }
        if ($mode === 'guitar') {
            [$s, $f] = ['az' => ['sim', 'lad'], 'ru' => ['струна', 'лад'], 'en' => ['string', 'fret']][$lang] ?? ['sim', 'lad'];

            return implode('; ', array_map(function ($c) use ($s, $f) {
                [$a, $b] = explode(':', $c[0]);

                return "$a $s – $b $f";
            }, $parsed));
        }
        if (count($parsed) === 1 && count($parsed[0]) === 1) {
            $p = self::parse($parsed[0][0]);

            return self::upperFirst(self::name($p, $names, $lang)).' ('.self::LETTERS[$p['step']].[-2 => '𝄫', -1 => '♭', 0 => '', 1 => '♯', 2 => '𝄪'][$p['alter']].$p['octave'].')';
        }

        return implode(', ', array_map(fn ($c) => implode('+', array_map(fn ($p) => self::name(self::parse($p), $names, $lang, true), $c)), $parsed));
    }

    // ── Never giving the answer away ─────────────────────────────────────

    /** A question that asks for a name: of a note, a key, an interval, a chord. Folded text. */
    private const ASKS_NAME = '/(*UCP)\bhansi (not|ses|akkord|interval|tonalliq|klavis|lad)|\bnot(un|lar|larin)? (ad|adi|adini|adlari)|\badini (yazin|tapin|deyin|mueyyen)|\bhansi notu|\bhansi notdur|\bne adlanir|\bkakaya not|\bkakaya klavish|\bkak nazyvaetsya|\bnazovite|какая нота|какой (интервал|аккорд|звук)|как называется|назовите|\bwhich (note|key|chord|interval)|\bname (the|this|each)|\bwhat (note|chord|interval|key)/u';

    /**
     * The figure with nothing on it that names what the question asks: the
     * names written under notes or on keys, and labels that spell a note.
     * Labels the question points with ("?", "1", "A") stay.
     *
     * @param  array<string, mixed>  $figure
     * @return array<string, mixed>
     */
    public static function hideAnswer(array $figure, string $prompt): array
    {
        if (($figure['kind'] ?? null) !== 'music' || ! preg_match(self::ASKS_NAME, ExamRequestInterpreter::fold(strip_tags($prompt)))) {
            return $figure;
        }
        // A label that points stays: "?", a number, a letter that is no note's (H–Z). Words and A–G name a note.
        $keeps = fn ($label) => is_string($label) && preg_match('/^(\?|\d{1,2}|[H-Z])$/u', $label) === 1;
        if (isset($figure['stave'])) {
            unset($figure['stave']['labels']);
            $figure['stave']['items'] = array_map(function ($it) use ($keeps) {
                if (($it['t'] ?? null) === 'note' && isset($it['label']) && ! $keeps($it['label'])) {
                    unset($it['label']);
                }

                return $it;
            }, $figure['stave']['items'] ?? []);
        }
        if (isset($figure['piano'])) {
            unset($figure['piano']['labels']);
        }
        if (isset($figure['guitar'])) {
            $figure['guitar']['marks'] = array_map(function ($m) use ($keeps) {
                if (isset($m['label']) && ! $keeps($m['label'])) {
                    unset($m['label']);
                }

                return $m;
            }, $figure['guitar']['marks'] ?? []);
        }

        return $figure;
    }

    // ── The model's short note list ──────────────────────────────────────

    /**
     * Stave items from the model's tokens: "G4/q", "C4+E4+G4/h", "D5/q." (dotted),
     * "A4/q:?" (a label under it), "r/q" (a rest), "|" (a bar line), "?" (the
     * place the student fills). Tokens that do not read are dropped.
     *
     * @param  list<mixed>  $tokens
     * @return list<array<string, mixed>>
     */
    public static function itemsFromTokens(array $tokens): array
    {
        $items = [];
        foreach ($tokens as $tok) {
            if (! is_string($tok)) {
                continue;
            }
            $tok = trim($tok);
            if ($tok === '|') {
                $items[] = ['t' => 'bar'];
            } elseif ($tok === '?') {
                $items[] = ['t' => 'slot'];
            } elseif (preg_match('#^(r|[^/]+)/([whqes])(\.)?(?::(.{1,6}))?$#u', $tok, $m)) {
                $dot = ($m[3] ?? '') === '.';
                if ($m[1] === 'r') {
                    $items[] = ['t' => 'rest', 'd' => $m[2]] + ($dot ? ['dot' => true] : []);

                    continue;
                }
                $p = array_values(array_filter(array_map([self::class, 'normalize'], explode('+', $m[1]))));
                if ($p !== []) {
                    $label = isset($m[4]) && $m[4] !== '' ? $m[4] : null;
                    $items[] = ['t' => 'note', 'p' => $p, 'd' => $m[2]] + ($dot ? ['dot' => true] : []) + ($label !== null ? ['label' => $label] : []);
                }
            }
        }

        return $items;
    }

    /** @param list<array<string, mixed>> $items @return list<string> the tokens itemsFromTokens reads back */
    public static function tokensFromItems(array $items): array
    {
        return array_values(array_filter(array_map(fn ($it) => match ($it['t'] ?? null) {
            'bar' => '|',
            'slot' => '?',
            'rest' => 'r/'.$it['d'].(! empty($it['dot']) ? '.' : ''),
            'note' => implode('+', $it['p']).'/'.$it['d'].(! empty($it['dot']) ? '.' : '').(isset($it['label']) ? ':'.$it['label'] : ''),
            default => null,
        }, $items)));
    }

    private static function upperFirst(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)).mb_substr($s, 1);
    }
}
