<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * Chemistry worked out by code: a formula's atoms ("Ca(OH)2", "CuSO4·5H2O",
 * charges), whether an equation balances (atoms and charge alike on both
 * sides), and the school calculations a question asks — molar mass, moles,
 * mass, gas volume, particles, mass fraction, amounts from an equation, and
 * an atom's protons, neutrons and electrons — from the masses school books
 * use (Elements::schoolMass). solve() answers only what it reads for sure.
 */
final class ChemMath
{
    /**
     * The atoms of one formula and its charge: "Ca(OH)2" → [Ca 1, O 2, H 2], 0;
     * "SO4^2-" → [S 1, O 4], −2. Null when it does not read as a formula.
     *
     * @return array{atoms: array<string, int>, charge: int}|null
     */
    public static function atoms(string $formula): ?array
    {
        $f = trim($formula);
        $f = preg_replace('/\((aq|g|s|l)\)$/', '', $f) ?? $f;
        $charge = 0;
        // A charge at the end: "^2-", "^+", "3+" right after a closing letter or bracket ("Fe3+").
        if (preg_match('/\^?\{?(\d*)([+-])\}?$/', $f, $m) && strlen($m[0]) < strlen($f)) {
            $charge = ($m[2] === '+' ? 1 : -1) * ($m[1] === '' ? 1 : (int) $m[1]);
            $f = substr($f, 0, -strlen($m[0]));
        }
        $total = [];
        // A hydrate: parts joined by · or *, each with its own count in front.
        foreach (preg_split('/\s*[·*.]\s*/u', $f) as $part) {
            if (! preg_match('/^(\d*)(.+)$/', $part, $p)) {
                return null;
            }
            $times = $p[1] === '' ? 1 : (int) $p[1];
            $counts = self::group($p[2]);
            if ($counts === null) {
                return null;
            }
            foreach ($counts as $el => $n) {
                $total[$el] = ($total[$el] ?? 0) + $n * $times;
            }
        }

        return $total === [] ? null : ['atoms' => $total, 'charge' => $charge];
    }

    /** @return array<string, int>|null the atoms of a formula without a coefficient, brackets nested */
    private static function group(string $s): ?array
    {
        $stack = [[]];
        $len = strlen($s);
        for ($i = 0; $i < $len;) {
            $c = $s[$i];
            if ($c === '(' || $c === '[') {
                $stack[] = [];
                $i++;
            } elseif ($c === ')' || $c === ']') {
                if (count($stack) < 2) {
                    return null;
                }
                $i++;
                preg_match('/^\d*/', substr($s, $i), $d);
                $n = $d[0] === '' ? 1 : (int) $d[0];
                $i += strlen($d[0]);
                $inner = array_pop($stack);
                foreach ($inner as $el => $k) {
                    $stack[count($stack) - 1][$el] = ($stack[count($stack) - 1][$el] ?? 0) + $k * $n;
                }
            } elseif (preg_match('/^([A-Z][a-z]?)(\d*)/', substr($s, $i), $m)) {
                $stack[count($stack) - 1][$m[1]] = ($stack[count($stack) - 1][$m[1]] ?? 0) + ($m[2] === '' ? 1 : (int) $m[2]);
                $i += strlen($m[0]);
            } else {
                return null;
            }
        }

        return count($stack) === 1 ? $stack[0] : null;
    }

    /**
     * Whether an equation ("2H2 + O2 -> 2H2O", "\ce{…}", ⇌) balances: the same
     * atoms and the same charge on both sides. Null when it does not read.
     */
    /**
     * A plus typed without spaces between two formulas ("2H2+O2") is "plus",
     * not a charge (frontend lib/katex.ts tidyChem); "Fe3+", "H+ + OH-" stay.
     */
    public static function tidy(string $ce): string
    {
        return preg_replace('/(?<=[A-Za-z0-9)\]])\+(?=\d*[A-Z(\[])/', ' + ', $ce) ?? $ce;
    }

    public static function balanced(string $equation): ?bool
    {
        $e = self::tidy(preg_replace('/\\\\ce\s*\{([\s\S]*)\}/u', '$1', trim(str_replace('$', '', $equation))) ?? $equation);
        $e = str_replace(['→', '⇌', '<=>', '<->', '='], ['->', '->', '->', '->', '->'], $e);
        $e = preg_replace('/->\[[^\]]*\]/u', '->', $e) ?? $e;
        $sides = explode('->', $e);
        if (count($sides) !== 2) {
            return null;
        }
        $sum = [];
        foreach ($sides as $k => $side) {
            $sum[$k] = ['atoms' => [], 'charge' => 0];
            foreach (preg_split('/\s+\+\s+/', trim($side)) as $term) {
                // A gas ↑ or precipitate ↓ mark, a coefficient in front.
                $term = preg_replace('/\s+[\^v]$/', '', trim($term)) ?? $term;
                if (! preg_match('/^(\d*)\s*(.+)$/', $term, $m)) {
                    return null;
                }
                $a = self::atoms($m[2]);
                if ($a === null) {
                    return null;
                }
                $n = $m[1] === '' ? 1 : (int) $m[1];
                foreach ($a['atoms'] as $el => $c) {
                    $sum[$k]['atoms'][$el] = ($sum[$k]['atoms'][$el] ?? 0) + $c * $n;
                }
                $sum[$k]['charge'] += $a['charge'] * $n;
            }
            ksort($sum[$k]['atoms']);
        }

        return $sum[0] === $sum[1];
    }

    /** @return list<string> every equation (\ce{… -> …}) written in a text */
    public static function equationsIn(string $text): array
    {
        preg_match_all('/\\\\ce\s*\{([^{}]*(?:->|<=>)[^{}]*)\}/u', $text, $m);

        return $m[1];
    }

    /** Molar volume of a gas at normal conditions (L/mol) and Avogadro's number, as school books write them. */
    public const VM = 22.4;

    public const NA = 6.02e23;

    /** The molar mass of a formula from school masses ("H2SO4" → 98, "CuSO4·5H2O" → 250), or null. */
    public static function molarMass(string $formula): ?float
    {
        $a = self::atoms($formula);
        if ($a === null) {
            return null;
        }
        $m = 0.0;
        foreach ($a['atoms'] as $el => $n) {
            $z = Elements::z($el);
            $am = $z !== null ? Elements::schoolMass($z) : null;
            if ($am === null) {
                return null;
            }
            $m += $am * $n;
        }

        return round($m, 3);
    }

    /** A question's text as plain text: tags, $…$ and \ce{} wrappers gone, LaTeX products and powers as "·" and "^". */
    private static function plain(string $text): string
    {
        $t = strip_tags($text);
        $t = preg_replace('/\\\\ce\s*\{([^{}]*)\}/u', '$1', $t) ?? $t;
        // A formula written as maths: \text{H}_{2}\text{O}_{2}, H_2SO_4 → H2O2, H2SO4.
        $t = preg_replace('/\\\\(?:text|mathrm)\s*\{([^{}]*)\}/u', '$1', $t) ?? $t;
        $t = preg_replace('/(?<=[A-Za-z)])_\{?(\d+)\}?/u', '$1', $t) ?? $t;
        $t = str_replace(['$', '\\cdot', '\\times', '×', '\\,', '{', '}'], ['', '·', '·', '·', '', '', ''], $t);
        // Superscript digits ("10²³") as a power.
        $t = preg_replace_callback('/([⁻]?[⁰¹²³⁴⁵⁶⁷⁸⁹]+)/u', fn ($m) => '^'.strtr($m[1], ['⁻' => '-', '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4', '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9']), $t) ?? $t;

        return $t;
    }

    /** The number written ("196 q", "0,5", "1,204·10^24", "3.01×10²³"), or null. */
    public static function number(string $text): ?float
    {
        $t = self::plain($text);
        if (preg_match('/(-?\d+(?:[.,]\d+)?)\s*·\s*10\s*\^\s*\(?(-?\d+)/u', $t, $m)) {
            return (float) str_replace(',', '.', $m[1]) * 10 ** (int) $m[2];
        }

        return preg_match('/-?\d+(?:[.,]\d+)?/', str_replace(' ', '', $t), $m) ? (float) str_replace(',', '.', $m[0]) : null;
    }

    /** @return list<string> the formulas a text writes (in \ce{} or plain, like "H2SO4"), equations left out, each once */
    public static function formulasIn(string $text): array
    {
        $found = [];
        preg_match_all('/\\\\ce\s*\{([^{}]*)\}/u', $text, $m);
        foreach ($m[1] as $f) {
            if (! preg_match('/->|<=>|→|⇌|\s\+\s/u', $f)) {
                $found[] = trim(preg_replace('/\((aq|g|s|l)\)|\s+[\^v]$/u', '', $f) ?? $f);
            }
        }
        // Formulas written without \ce (plain "H2SO4", or as maths): a digit or two capitals, every symbol a real element.
        $bare = self::plain(preg_replace('/\\\\ce\s*\{[^{}]*\}/u', ' ', $text) ?? '');
        preg_match_all('/(?<![\p{L}\d])((?:[A-Z][a-z]?\d*|\((?:[A-Z][a-z]?\d*)+\)\d+)+)(?![\p{L}])/u', $bare, $b);
        foreach ($b[1] as $f) {
            if (preg_match('/\d|[A-Z].*[A-Z]/', $f)) {
                $found[] = $f;
            }
        }
        $out = [];
        foreach ($found as $f) {
            $a = self::atoms($f);
            if ($a !== null && array_filter(array_keys($a['atoms']), fn ($el) => Elements::z($el) === null) === []) {
                $out[self::key($a['atoms'])] ??= $f;
            }
        }

        return array_values($out);
    }

    /** @param array<string, int> $atoms */
    private static function key(array $atoms): string
    {
        ksort($atoms);

        return json_encode($atoms);
    }

    /**
     * The amounts a question gives, by unit: grams, moles, litres (a gas),
     * particles (×10^n). A kind given twice with different numbers is left
     * out (the question is about more than one thing).
     *
     * @return array{mass?: float, moles?: float, volume?: float, particles?: float}
     */
    public static function givens(string $text): array
    {
        $t = self::plain($text);
        $units = [
            'particles' => '(\d+(?:[.,]\d+)?)\s*·\s*10\s*\^\s*\(?(-?\d+)',
            'mass' => '(\d+(?:[.,]\d+)?)\s*(?:q|qr|qram|g|gr|gram|г|гр|грамм\p{L}*)(?![\p{L}])',
            'moles' => '(\d+(?:[.,]\d+)?)\s*(?:mol|моль|моля|молей)(?![\p{L}])',
            'volume' => '(\d+(?:[.,]\d+)?)\s*(?:l|L|litr|litre|liter|dm\^?3|dm³|л|литр\p{L}*|дм\^?3)(?![\p{L}])',
        ];
        $out = [];
        foreach ($units as $kind => $re) {
            preg_match_all('/'.$re.'/u', $t, $m, PREG_SET_ORDER);
            $values = array_unique(array_map(fn ($x) => $kind === 'particles' ? (float) str_replace(',', '.', $x[1]) * 10 ** (int) $x[2] : (float) str_replace(',', '.', $x[1]), $m));
            if (count($values) === 1) {
                $out[$kind] = reset($values);
            }
        }

        return $out;
    }

    /** What a question asks to compute, read from its words (az, ru, en); null when it is none of these or unclear. */
    public static function asked(string $text): ?string
    {
        $f = ExamRequestInterpreter::fold(self::plain($text));
        $tests = [
            'concentration' => '/molyar qatil|molyar konsentras|молярн\w* концентрац|molarity|molar concentration/u',
            'fraction' => '/kutle pay|массов\w* дол|mass fraction|percentage by mass|faizle (kutle|miqdar)/u',
            'molar_mass' => '/molyar kutle|nisbi molekul kutle|молярн\w* масс|относительн\w* молекулярн\w* масс|molar mass|relative molecular mass/u',
            'mass_number' => '/kutle ededi(ni|ne)? (nece|neye|hesabla|tap)|kutle ededi nedir|массов\w* числ\w* (равно|атома|элемента)?\s*\??$|чему равно массовое число|what is the mass number/u',
            'neutrons' => '/neytron(larin)? say|nece neytron|сколько нейтрон|число нейтрон|how many neutrons|number of neutrons/u',
            'protons' => '/proton(larin)? say|nece proton|сколько протон|число протон|how many protons|number of protons/u',
            'electrons' => '/elektron(larin)? (umumi )?say|nece elektron|сколько электрон|число электрон|how many electrons|number of electrons/u',
            'particles' => '/molekul(larin)? say|nece molekul|число молекул|количество молекул|сколько молекул|number of molecules|how many molecules/u',
            'moles' => '/nece mol|madde miqdar|mol miqdar|mol(larin)? say|количеств\w* веществ|сколько моль|число моль|how many moles|amount of substance|number of moles/u',
            'volume' => '/hecm|nece litr|nece l\b|объ[её]м|сколько литр|volume|how many lit/u',
            'mass' => '/kutlesi|kutlesin|nece q(ram)?(?!\p{L})|масс[аыу](?! дол)|сколько грамм|what mass|mass of|the mass/u',
        ];
        $hit = array_keys(array_filter($tests, fn ($re) => preg_match($re, $f) === 1));
        // The more specific reading wins: "kütlə payı" is not "kütləsi", "molyar kütlə" is not a mass.
        foreach (['concentration', 'fraction', 'molar_mass', 'mass_number', 'neutrons', 'protons', 'electrons', 'particles', 'moles', 'volume', 'mass'] as $k) {
            if (in_array($k, $hit, true)) {
                return $k;
            }
        }

        return null;
    }

    /**
     * The answer to a school chemistry calculation, worked out from the
     * question alone: ['value' => …, 'name' => what was asked]. Null when the
     * question is not one of these or does not read for sure (two substances
     * where one is expected, a missing given, an equation that does not
     * balance…) — a question left unchecked is better than a key wrongly moved.
     *
     * @return array{value: float, name: string}|null
     */
    public static function solve(string $prompt): ?array
    {
        $asked = self::asked($prompt);
        if ($asked === null) {
            return null;
        }
        $plain = self::plain($prompt);
        $f = ExamRequestInterpreter::fold($plain);

        // A solution: the solute's share of it, or its molar concentration.
        if ($asked === 'fraction' && ($w = self::solutionFraction($plain, $f)) !== null) {
            return ['value' => $w, 'name' => $asked];
        }
        if ($asked === 'concentration') {
            return self::concentration($prompt, $plain);
        }

        // An atom: protons, neutrons, electrons, its mass number.
        if (in_array($asked, ['mass_number', 'neutrons', 'protons', 'electrons'], true)) {
            return self::atomFact($asked, $prompt, $f);
        }

        $equations = self::equationsIn($prompt);
        if ($equations !== []) {
            return count($equations) === 1 ? self::fromEquation($asked, $prompt, $equations[0]) : null;
        }
        $formulas = self::formulasIn($prompt);
        // Two substances, one made from the other, no equation written: the element they share decides.
        if (count($formulas) === 2) {
            return self::fromSharedElement($asked, $prompt, $f, $formulas);
        }
        if (count($formulas) !== 1) {
            return null;
        }
        $M = self::molarMass($formulas[0]);
        if ($M === null || $M <= 0) {
            return null;
        }
        if ($asked === 'molar_mass') {
            return ['value' => $M, 'name' => $asked];
        }
        if ($asked === 'fraction') {
            $atoms = self::atoms($formulas[0])['atoms'];
            $el = null;
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($plain)) as $w) {
                if (($z = Elements::byName($w)) !== null && isset($atoms[Elements::symbol($z)])) {
                    $el = Elements::symbol($z);
                    break;
                }
            }
            if ($el === null) {
                return null;
            }

            return ['value' => round($atoms[$el] * Elements::schoolMass(Elements::z($el)) / $M * 100, 3), 'name' => $asked];
        }

        $n = self::molesFrom(self::givens($prompt), $M, $asked);

        return $n === null ? null : self::amountAs($asked, $n, $M);
    }

    /** Moles from the one amount a question gives (not the kind it asks for); null when none or several. */
    private static function molesFrom(array $givens, float $M, string $asked): ?float
    {
        unset($givens[$asked]);
        if (count($givens) !== 1) {
            return null;
        }
        $kind = array_key_first($givens);
        $v = $givens[$kind];

        return match ($kind) {
            'mass' => $v / $M,
            'volume' => $v / self::VM,
            'particles' => $v / self::NA,
            'moles' => $v,
            default => null,
        };
    }

    /** @return array{value: float, name: string}|null moles as the asked amount */
    private static function amountAs(string $asked, float $n, float $M): ?array
    {
        $value = match ($asked) {
            'moles' => $n,
            'mass' => $n * $M,
            'volume' => $n * self::VM,
            'particles' => $n * self::NA,
            default => null,
        };

        return $value === null ? null : ['value' => round($value, 6), 'name' => $asked];
    }

    /**
     * An amount of one substance from the amount of another in a balanced
     * equation: the two substances are the two formulas the question writes
     * outside the equation, the given one next to its amount.
     *
     * @return array{value: float, name: string}|null
     */
    private static function fromEquation(string $asked, string $prompt, string $equation): ?array
    {
        if (self::balanced($equation) !== true || ! in_array($asked, ['moles', 'mass', 'volume', 'particles'], true)) {
            return null;
        }
        // The equation's terms: formula key => coefficient.
        $coef = [];
        $e = str_replace(['→', '⇌', '<=>'], '->', self::tidy($equation));
        $e = preg_replace('/->\[[^\]]*\]/u', '->', $e) ?? $e;
        foreach (preg_split('/->|\s\+\s/u', $e) as $term) {
            $term = trim(preg_replace('/\((aq|g|s|l)\)|\s+[\^v]$/u', '', trim($term)) ?? $term);
            if (! preg_match('/^(\d*)\s*(.+)$/', $term, $m) || ($a = self::atoms($m[2])) === null) {
                return null;
            }
            $coef[self::key($a['atoms'])] = ['n' => $m[1] === '' ? 1 : (int) $m[1], 'f' => $m[2]];
        }
        $outside = str_replace('\\ce{'.$equation.'}', ' ', $prompt);
        $formulas = self::formulasIn($outside);
        if (count($formulas) !== 2) {
            return null;
        }
        // The given substance is the one written nearest the amount (grams from grams is fine here).
        $picked = self::givenNearAmount($outside, $formulas);
        if ($picked === null) {
            return null;
        }
        [$given, $wanted, $amount] = $picked;
        $kg = self::key(self::atoms($given)['atoms']);
        $kw = self::key(self::atoms($wanted)['atoms']);
        if (! isset($coef[$kg], $coef[$kw])) {
            return null;
        }
        $Mg = self::molarMass($given);
        $Mw = self::molarMass($wanted);
        if (! $Mg || ! $Mw) {
            return null;
        }
        $n = self::molesFrom($amount, $Mg, '');

        return $n === null ? null : self::amountAs($asked, $n * $coef[$kw]['n'] / $coef[$kg]['n'], $Mw);
    }

    /**
     * One substance made from another with no equation written ("2 mol
     * CaCO₃ parçalandıqda neçə qram CaO alınır?"): every atom of the element
     * both share (other than H and O) goes from one into the other, so their
     * moles relate by its counts — Ca 1 : 1, Fe₂O₃ → Fe 1 : 2. Only when the
     * question says the second is formed, and the given one stands nearest
     * the amount.
     *
     * @param  list<string>  $formulas
     * @return array{value: float, name: string}|null
     */
    private static function fromSharedElement(string $asked, string $prompt, string $folded, array $formulas): ?array
    {
        if (! in_array($asked, ['moles', 'mass', 'volume', 'particles'], true)
            || ! preg_match('/(*UCP)alin(ir|ar|di|an)|emele gel|elde (edil|olun)|получ|образ(ует|уется|овал)|выдел|obtained|produced|formed|yield/u', $folded)) {
            return null;
        }
        $picked = self::givenNearAmount($prompt, $formulas);
        if ($picked === null) {
            return null;
        }
        [$given, $wanted, $amount] = $picked;
        $ag = self::atoms($given)['atoms'];
        $aw = self::atoms($wanted)['atoms'];
        $shared = array_values(array_diff(array_keys(array_intersect_key($ag, $aw)), ['H', 'O']));
        if (count($shared) !== 1) {
            return null;
        }
        $el = $shared[0];
        $Mg = self::molarMass($given);
        $Mw = self::molarMass($wanted);
        $n = $Mg && $Mw ? self::molesFrom($amount, $Mg, '') : null;

        return $n === null ? null : self::amountAs($asked, $n * $ag[$el] / $aw[$el], $Mw);
    }

    /**
     * Of two formulas a question writes, the one nearest the one amount it
     * gives — the substance it starts from — and the other one.
     *
     * @param  list<string>  $formulas
     * @return array{0: string, 1: string, 2: array<string, float>}|null
     */
    private static function givenNearAmount(string $text, array $formulas): ?array
    {
        $plain = self::plain($text);
        $amounts = self::givens($text);
        if (count($amounts) !== 1 || count($formulas) !== 2) {
            return null;
        }
        $kind = array_key_first($amounts);
        $num = rtrim(rtrim(number_format($amounts[$kind], 6, '.', ''), '0'), '.');
        $at = null;
        foreach ([$num, str_replace('.', ',', $num)] as $written) {
            if (($p = mb_strpos($plain, $written)) !== false) {
                $at = $p;
                break;
            }
        }
        $dist = [];
        foreach ($formulas as $i => $fx) {
            // The whole formula ("Fe" is not the start of "Fe2O3").
            $p = preg_match('/(?<![A-Za-z0-9])'.preg_quote($fx, '/').'(?![a-z0-9])/u', $plain, $m, PREG_OFFSET_CAPTURE) ? mb_strlen(substr($plain, 0, $m[0][1])) : false;
            $dist[$i] = $at === null || $p === false ? INF : abs($p - $at);
        }
        asort($dist);
        [$near, $second] = array_keys($dist);
        if ($dist[$near] === INF || $dist[$second] - $dist[$near] < 5) {
            return null;
        }

        return [$formulas[$near], $formulas[$second], [$kind => $amounts[$kind]]];
    }

    /** @return array{value: float, name: string}|null an atom's protons, neutrons, electrons or mass number */
    private static function atomFact(string $asked, string $prompt, string $folded): ?array
    {
        if ($asked === 'mass_number') {
            if (preg_match('/(\d+)\s*(proton|протон)/u', $folded, $p) && preg_match('/(\d+)\s*(neytron|нейтрон|neutron)/u', $folded, $n)) {
                return ['value' => (float) ((int) $p[1] + (int) $n[1]), 'name' => $asked];
            }

            return null;
        }
        // The element: a symbol with its mass number ("^{35}Cl", "35Cl") or named, the mass number written by it.
        $plain = self::plain($prompt);
        $z = null;
        $a = null;
        $charge = 0;
        if (preg_match('/\^?\(?(\d{1,3})\)?\s*([A-Z][a-z]?)(?![a-z])/u', $plain, $m) && ($zz = Elements::z($m[2])) !== null && (int) $m[1] >= $zz) {
            [$z, $a] = [$zz, (int) $m[1]];
        }
        if ($z === null) {
            foreach (self::formulasIn($prompt) as $fx) {
                $at = self::atoms($fx);
                if ($at !== null && count($at['atoms']) === 1 && reset($at['atoms']) === 1) {
                    $z = Elements::z(array_key_first($at['atoms']));
                    $charge = $at['charge'];
                }
            }
        }
        if ($z === null) {
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($plain)) as $w) {
                if (($z = Elements::byName($w)) !== null) {
                    break;
                }
            }
        }
        if ($z === null) {
            return null;
        }
        if ($a === null && preg_match('/(kutle ededi|массов\w* числ\w*|mass number)\D{0,20}(\d{1,3})/u', $folded, $m)) {
            $a = (int) $m[2];
        }

        return match ($asked) {
            'protons' => ['value' => (float) $z, 'name' => $asked],
            'electrons' => ['value' => (float) ($z - $charge), 'name' => $asked],
            'neutrons' => $a !== null && $a >= $z ? ['value' => (float) ($a - $z), 'name' => $asked] : null,
            default => null,
        };
    }

    /**
     * A solute's mass fraction in a solution (%): "20 q duz 80 q suda həll
     * edildi" (20 / (20 + 80)), "200 q məhlulda 30 q duz" (30 / 200). Exactly
     * two masses, one of them named as the water or as the solution.
     */
    private static function solutionFraction(string $plain, string $folded): ?float
    {
        if (! preg_match_all('/(\d+(?:[.,]\d+)?)\s*(?:q|qr|qram|g|gr|gram|г|гр|грамм\p{L}*)(?![\p{L}])\s*(\p{L}*)/u', $plain, $m, PREG_SET_ORDER) || count($m) !== 2) {
            return null;
        }
        $num = fn ($x) => (float) str_replace(',', '.', $x[1]);
        $word = fn ($x) => \App\Services\ExamRequestInterpreter::fold(mb_strtolower($x[2]));
        foreach ([0, 1] as $i) {
            $other = $m[1 - $i];
            $w = $word($m[$i]);
            if (preg_match('/^(su|suda|suyun|suya|воды|воде|вода|water)$/u', $w) && $num($m[$i]) + $num($other) > 0) {
                return round($num($other) / ($num($m[$i]) + $num($other)) * 100, 3);
            }
            if (preg_match('/^(mehlul|mehlulda|mehlulun|mehlula|раствор\p{L}*|solution)$/u', $w) && $num($m[$i]) > $num($other)) {
                return round($num($other) / $num($m[$i]) * 100, 3);
            }
        }

        return null;
    }

    /** @return array{value: float, name: string}|null a solution's molar concentration (mol/L) from its solute and volume */
    private static function concentration(string $prompt, string $plain): ?array
    {
        $litres = null;
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:ml|мл)(?![\p{L}])/u', $plain, $ml)) {
            $litres = (float) str_replace(',', '.', $ml[1]) / 1000;
        } elseif (isset(self::givens($prompt)['volume'])) {
            $litres = self::givens($prompt)['volume'];
        }
        if (! $litres) {
            return null;
        }
        $g = self::givens($prompt);
        $n = $g['moles'] ?? null;
        if ($n === null && isset($g['mass'])) {
            $formulas = self::formulasIn($prompt);
            $M = count($formulas) === 1 ? self::molarMass($formulas[0]) : null;
            $n = $M ? $g['mass'] / $M : null;
        }

        return $n === null ? null : ['value' => round($n / $litres, 6), 'name' => 'concentration'];
    }

    /** Whether a written number is the computed one, allowing for school rounding (and a fraction written as 0.33 for 33 %). */
    public static function matches(float $written, float $value, string $name): bool
    {
        // A molar mass to the school's rounding (HCl 36.5 or 36.46, never 37); other amounts within 1 %.
        $close = fn (float $w) => abs($w - $value) <= ($name === 'molar_mass' ? 0.3 : max(0.01 * abs($value), 0.011));
        if ($name === 'fraction') {
            return $close($written) || $close($written * 100) || abs($written - $value) <= 0.6;
        }

        return $close($written);
    }
}
