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
        // A piano's keys read low to high, however they were tapped.
        if ($mode === 'piano') {
            usort($parsed, fn ($x, $y) => self::midi(self::parse($x[0])) <=> self::midi(self::parse($y[0])));
        }
        if (count($parsed) === 1 && count($parsed[0]) === 1) {
            $p = self::parse($parsed[0][0]);

            return self::upperFirst(self::name($p, $names, $lang)).' ('.self::LETTERS[$p['step']].[-2 => '𝄫', -1 => '♭', 0 => '', 1 => '♯', 2 => '𝄪'][$p['alter']].$p['octave'].')';
        }

        return implode(', ', array_map(fn ($c) => implode('+', array_map(fn ($p) => self::name(self::parse($p), $names, $lang, true), $c)), $parsed));
    }

    // ── Checking the AI's keys ───────────────────────────────────────────

    /** What a question asks, by its (folded) words: a note's name, an interval, a chord, a key, beats. */
    public static function asked(string $prompt): ?string
    {
        $t = ExamRequestInterpreter::fold(strip_tags($prompt));

        return match (true) {
            preg_match('/(*UCP)\binterval|интервал/u', $t) === 1 => 'interval',
            preg_match('/(*UCP)\btonalliq|тональност|\bkey of|\bwhich key|\bwhat key/u', $t) === 1 => 'key',
            preg_match('/(*UCP)\bakkord|\buscses|аккорд|трезвучи|\bchord|\btriad/u', $t) === 1 => 'chord',
            preg_match('/(*UCP)\bnece xal|\bxal(dir|dan|i)?\b|\bnece vurus|\bneçə vuruş|сколько (долей|четвертей)|\bhow many beats|\bbeats?\b/u', $t) === 1 => 'beats',
            preg_match(self::ASKS_NAME, $t) === 1 || preg_match('/(*UCP)\bhansi not|\bnot(u|dur)? hansi|\bnotu(n)? ad|\bhansi notu|\bwhich note|какая нота|какую ноту/u', $t) === 1 => 'name',
            default => null,
        };
    }

    private const ORDINALS = ['birinci' => 1, 'ikinci' => 2, 'ucuncu' => 3, 'dorduncu' => 4, 'besinci' => 5, 'altinci' => 6, 'yeddinci' => 7, 'sekkizinci' => 8, 'doqquzuncu' => 9, 'onuncu' => 10,
        'первая' => 1, 'первой' => 1, 'вторая' => 2, 'второй' => 2, 'третья' => 3, 'третьей' => 3, 'четвертая' => 4, 'четвертой' => 4, 'пятая' => 5, 'пятой' => 5, 'шестая' => 6, 'шестой' => 6,
        'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8];

    /** @return list<list<array{step:int, alter:int, octave:int}>> the stave's notes and chords in order */
    private static function chords(array $figure): array
    {
        $out = [];
        foreach ($figure['stave']['items'] ?? [] as $it) {
            if (($it['t'] ?? null) === 'note') {
                $out[] = array_values(array_filter(array_map([self::class, 'parse'], $it['p'] ?? [])));
            }
        }

        return $out;
    }

    /** @return list<array{step:int, alter:int, octave:int}> the piano's marked keys or the guitar's sounding notes, low to high */
    private static function sounding(array $figure): array
    {
        if (($figure['view'] ?? null) === 'piano') {
            $ps = array_values(array_filter(array_map([self::class, 'parse'], $figure['piano']['marked'] ?? [])));
        } elseif (($figure['view'] ?? null) === 'guitar') {
            $ps = array_map(fn ($m) => self::ofMidi(self::GUITAR_TUNING[$m['s'] - 1] + $m['f']), $figure['guitar']['marks'] ?? []);
            foreach ($figure['guitar']['open'] ?? [] as $s) {
                $ps[] = self::ofMidi(self::GUITAR_TUNING[$s - 1]);
            }
        } else {
            return [];
        }
        usort($ps, fn ($a, $b) => self::midi($a) <=> self::midi($b));

        return $ps;
    }

    /**
     * The pitches a question is about: the note marked "?", the nth note
     * named in words, the only note there is; or all notes for an interval
     * or a chord. Null when it is not clear which.
     *
     * @return list<array{step:int, alter:int, octave:int}>|null
     */
    private static function subject(array $figure, string $asked, string $prompt): ?array
    {
        $view = $figure['view'] ?? null;
        if ($view !== 'stave') {
            $ps = self::sounding($figure);
            $want = ['name' => 1, 'interval' => 2, 'chord' => 3][$asked] ?? null;

            return $want !== null && count($ps) === $want ? $ps : null;
        }
        $chords = self::chords($figure);
        if ($asked === 'name') {
            $items = array_values(array_filter($figure['stave']['items'] ?? [], fn ($it) => ($it['t'] ?? null) === 'note'));
            $marked = array_keys(array_filter($items, fn ($it) => ($it['label'] ?? null) === '?'));
            if (count($marked) === 1) {
                $i = $marked[0];
            } else {
                $t = ExamRequestInterpreter::fold(strip_tags($prompt));
                $i = null;
                if (preg_match('/(*UCP)\b(\d{1,2})-?(ci|cu|cı|cü|ый|ой|ая|th|st|nd|rd)\b/u', $t, $m)) {
                    $i = (int) $m[1] - 1;
                } else {
                    foreach (self::ORDINALS as $w => $n) {
                        if (preg_match('/(*UCP)\b'.$w.'\b/u', $t)) {
                            $i = $n - 1;
                            break;
                        }
                    }
                }
                if ($i === null && preg_match('/(*UCP)\b(sonuncu|son not|последн|\blast\b)/u', $t)) {
                    $i = count($chords) - 1;
                }
                if ($i === null && count($chords) === 1) {
                    $i = 0;
                }
            }

            return $i !== null && isset($chords[$i]) && count($chords[$i]) === 1 ? $chords[$i] : null;
        }
        if ($asked === 'interval') {
            $flat = count($chords) === 1 ? $chords[0] : (count($chords) === 2 && count($chords[0]) === 1 && count($chords[1]) === 1 ? [$chords[0][0], $chords[1][0]] : []);

            return count($flat) === 2 ? $flat : null;
        }
        if ($asked === 'chord') {
            $flat = count($chords) === 1 ? $chords[0] : (count($chords) === 3 && max(array_map('count', $chords)) === 1 ? array_merge(...$chords) : []);

            return count($flat) === 3 ? $flat : null;
        }

        return null;
    }

    private const NAME_TOKENS = ['do' => 0, 're' => 1, 'mi' => 2, 'fa' => 3, 'sol' => 4, 'lya' => 5, 'la' => 5, 'si' => 6, 'ti' => 6,
        'до' => 0, 'ре' => 1, 'ми' => 2, 'фа' => 3, 'соль' => 4, 'ля' => 5, 'си' => 6];

    /** The note a piece of text names ("Sol", "fa diyez", "F#", "Si♭ (Bb3)"), as [step, alter], or null. */
    public static function nameIn(string $text): ?array
    {
        $t = mb_strtolower(trim(strip_tags($text)));
        $t = str_replace(['♯', '♭'], ['#', 'b'], $t);
        if (preg_match('/(?<![\p{L}])(соль|lya|sol|ля|до|ре|ми|фа|си|do|re|mi|fa|la|si|ti)(?![\p{L}])\s*(#|b(?![\p{L}])|диез|бемоль|diyez|bemol|sharp|flat|dies)?/u', $t, $m)) {
            $acc = $m[2] ?? '';

            return [self::NAME_TOKENS[$m[1]], in_array($acc, ['#', 'диез', 'diyez', 'sharp', 'dies'], true) ? 1 : ($acc !== '' ? -1 : 0)];
        }
        if (preg_match('/(?<![\p{L}])([a-g])\s*(#|b(?=\d|\s|$|[^\p{L}])|sharp|flat)?\d?(?![\p{L}])/u', $t, $m)) {
            $acc = $m[2] ?? '';

            return [array_search(strtoupper($m[1]), self::LETTERS, true), $acc === '#' || $acc === 'sharp' ? 1 : ($acc !== '' ? -1 : 0)];
        }

        return null;
    }

    private const INTERVAL_WORDS = ['prima' => 1, 'sekunda' => 2, 'tersiya' => 3, 'tersa' => 3, 'kvarta' => 4, 'kvinta' => 5, 'seksta' => 6, 'septima' => 7, 'oktava' => 8,
        'прима' => 1, 'секунд' => 2, 'терци' => 3, 'кварт' => 4, 'квинт' => 5, 'секст' => 6, 'септим' => 7, 'октав' => 8,
        'unison' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'octave' => 8];

    private const QUALITY_WORDS = ['xalis' => 'P', 'temiz' => 'P', 'boyuk' => 'M', 'kicik' => 'm', 'artirilmis' => 'A', 'azaldilmis' => 'd',
        'чист' => 'P', 'больш' => 'M', 'мал' => 'm', 'увелич' => 'A', 'уменьш' => 'd', 'perfect' => 'P', 'major' => 'M', 'minor' => 'm', 'augmented' => 'A', 'diminished' => 'd'];

    /**
     * Whether an option (or a blank's answer) is right for a music question:
     * true, false, or null when it cannot be told (the question or the option
     * does not read).
     */
    public static function judge(array $figure, string $prompt, string $option): ?bool
    {
        if (($figure['kind'] ?? null) !== 'music' || ($asked = self::asked($prompt)) === null) {
            return null;
        }
        $o = ExamRequestInterpreter::fold(strip_tags($option));
        if ($asked === 'key') {
            $st = $figure['stave'] ?? null;
            if ($st === null) {
                return null;
            }
            $mode = preg_match('/(*UCP)\bminor|минор|moll/u', $o) ? 'minor' : (preg_match('/(*UCP)\bmajor|мажор|dur\b/u', $o) ? 'major' : null);
            $name = self::nameIn($option);
            if ($mode === null || $name === null) {
                return null;
            }
            $tonic = self::keyOf((int) ($st['key'] ?? 0))[$mode];

            return $name === [$tonic['step'], $tonic['alter']];
        }
        if ($asked === 'beats') {
            $st = $figure['stave'] ?? null;
            $notes = array_values(array_filter($st['items'] ?? [], fn ($it) => in_array($it['t'] ?? null, ['note', 'rest'], true)));
            if ($st === null || count($notes) !== 1 || ! preg_match('/^\s*(\d+(?:[.,]\d+)?)/u', $option, $m)) {
                return null;
            }
            // Beats count in the time signature's unit (a quarter in 4/4, an eighth in 6/8).
            $unit = ($st['time'] ?? '4/4') === '6/8' ? 0.5 : (in_array($st['time'] ?? null, ['2/4', '3/4', '4/4', 'C'], true) || ! isset($st['time']) ? 1 : null);
            if ($unit === null) {
                return null;
            }

            return abs((float) str_replace(',', '.', $m[1]) - self::quarters($notes[0]['d'], ! empty($notes[0]['dot'])) / $unit) < 1e-9;
        }
        $ps = self::subject($figure, $asked, $prompt);
        if ($ps === null) {
            return null;
        }
        $exact = ($figure['view'] ?? null) === 'stave';
        if ($asked === 'name') {
            $n = self::nameIn($option);
            if ($n === null) {
                return null;
            }

            // On a stave the spelling counts; a key or a fret is the same sound either way.
            return $exact ? $n === [$ps[0]['step'], $ps[0]['alter']]
                : ((self::SEMITONE[$n[0]] + $n[1] + 12) % 12) === self::midi($ps[0]) % 12;
        }
        if ($asked === 'interval') {
            $iv = self::interval($ps[0], $ps[1]);
            $number = null;
            foreach (self::INTERVAL_WORDS as $w => $k) {
                if (preg_match('/(*UCP)'.$w.'/u', $o)) {
                    $number = $k;
                    break;
                }
            }
            if ($iv === null || $number === null) {
                return null;
            }
            $quality = null;
            foreach (self::QUALITY_WORDS as $w => $q) {
                if (preg_match('/(*UCP)\b'.$w.'/u', $o)) {
                    $quality = $q;
                    break;
                }
            }

            return $number === $iv['number'] && ($quality === null || $quality === $iv['quality']);
        }
        // A chord: its kind, and its root when the option names one.
        $tr = self::triad($ps);
        $kind = match (true) {
            preg_match('/(*UCP)\bartirilmis|увелич|augmented/u', $o) === 1 => 'augmented',
            preg_match('/(*UCP)\bazaldilmis|уменьш|diminished/u', $o) === 1 => 'diminished',
            preg_match('/(*UCP)\bminor|минор/u', $o) === 1 => 'minor',
            preg_match('/(*UCP)\bmajor|мажор/u', $o) === 1 => 'major',
            default => null,
        };
        if ($kind === null) {
            return null;
        }
        if ($tr === null) {
            return false;
        }
        $root = self::nameIn(preg_replace('/(?i)\b(major|minor)\b/u', '', $option) ?? $option);

        return $kind === $tr['quality'] && ($root === null || ($exact ? $root === [$tr['root']['step'], $tr['root']['alter']] : ((self::SEMITONE[$root[0]] + $root[1] + 12) % 12) === self::midi($tr['root']) % 12));
    }

    /** The right answer, as it would be written in a blank ("Sol", "Xalis kvarta", "Do major", "2"), or null. */
    public static function expected(array $figure, string $prompt, string $lang = 'az'): ?string
    {
        $asked = self::asked($prompt);
        $names = ($figure['names'] ?? null) === 'letters' ? 'letters' : 'solfege';
        if ($asked === null) {
            return null;
        }
        if ($asked === 'beats') {
            $notes = array_values(array_filter($figure['stave']['items'] ?? [], fn ($it) => in_array($it['t'] ?? null, ['note', 'rest'], true)));
            if (count($notes) !== 1 || ($figure['stave']['time'] ?? '4/4') === '6/8') {
                return null;
            }
            $b = self::quarters($notes[0]['d'], ! empty($notes[0]['dot']));

            return rtrim(rtrim(number_format($b, 2, '.', ''), '0'), '.');
        }
        if ($asked === 'key') {
            return null; // a signature means a major and a minor key: a blank cannot be filled for sure
        }
        $ps = self::subject($figure, $asked, $prompt);
        if ($ps === null) {
            return null;
        }

        return match ($asked) {
            'name' => self::upperFirst(self::name($ps[0], $names, $lang)),
            'interval' => ($iv = self::interval($ps[0], $ps[1])) ? (($n = self::intervalName($iv, $lang)) ? self::upperFirst($n) : null) : null,
            'chord' => ($tr = self::triad($ps)) ? self::upperFirst(self::name($tr['root'], $names, $lang)).' '.(['az' => ['major' => 'major', 'minor' => 'minor'], 'ru' => ['major' => 'мажор', 'minor' => 'минор']][$lang][$tr['quality']] ?? self::triadName($tr['quality'], $lang)) : null,
            default => null,
        };
    }

    /** The figure in words, for the AI reviewer: what is drawn and what follows from it. */
    public static function describe(array $figure, string $lang = 'az'): string
    {
        $view = $figure['view'] ?? 'stave';
        if ($view === 'stave') {
            $st = $figure['stave'] ?? [];
            $parts = [($st['clef'] ?? 'treble') === 'bass' ? 'bass clef' : 'treble clef'];
            $key = (int) ($st['key'] ?? 0);
            $k = self::keyOf($key);
            $parts[] = 'key signature '.($key === 0 ? 'none' : abs($key).($key > 0 ? ' sharp(s)' : ' flat(s)')).' ('.self::keyName($k['major'], 'major').' / '.self::keyName($k['minor'], 'minor').')';
            if (isset($st['time'])) {
                $parts[] = 'time '.$st['time'];
            }
            $dur = ['w' => 'whole', 'h' => 'half', 'q' => 'quarter', 'e' => 'eighth', 's' => 'sixteenth'];
            $items = [];
            $n = 0;
            foreach ($st['items'] ?? [] as $it) {
                $items[] = match ($it['t'] ?? null) {
                    'note' => (++$n).') '.implode('+', array_map(fn ($p) => self::name(self::parse($p), 'solfege', $lang).' ('.$p.')', $it['p'])).' '.($it['dot'] ?? false ? 'dotted ' : '').$dur[$it['d']].(isset($it['label']) ? ' labelled "'.$it['label'].'"' : ''),
                    'rest' => ($it['dot'] ?? false ? 'dotted ' : '').$dur[$it['d']].' rest',
                    'bar' => '|',
                    'slot' => '[empty place for the answer]',
                    default => '',
                };
            }

            return 'A stave: '.implode(', ', $parts).'. Notes in order: '.implode(' ', $items).'.';
        }
        $ps = self::sounding($figure);
        $names = implode(', ', array_map(fn ($p) => self::name($p, 'solfege', $lang).' ('.self::format($p).')', $ps));

        return $view === 'piano' ? "A piano keyboard with these keys marked: {$names}." : "A guitar chord diagram sounding (standard tuning): {$names}.";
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

    /** The question's figure with the notes of an answer drawn over it (the answer key, a student's sheet), or null. */
    public static function withAnswer(?array $figure, string $mode, mixed $answer): ?array
    {
        $parsed = self::parseAnswer($mode, $answer);
        if (($figure['kind'] ?? null) !== 'music' || $parsed === null) {
            return null;
        }

        return FigureSpec::clean(['extra' => $parsed] + $figure);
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
