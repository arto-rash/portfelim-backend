<?php

namespace App\Support;

use App\Models\Question;

/**
 * Deterministic auto-grading for the objective question types. One place for
 * the rules so the quiz submit endpoint, the teacher's submission detail and
 * the student's result view can never disagree.
 *
 * Answer wire formats (JSON map question_id => value):
 *   mcq / true_false  int     chosen option index
 *   open / fill_blank string  free text
 *   matching          int[]   index = left row, value = DISPLAY position chosen
 *                             in the shuffled right column
 *   ordering          int[]   DISPLAY positions in the student's chosen order
 *
 * Display positions are translated back to canonical indexes through the
 * question's deterministic shuffle (Question::shuffledIndexes), which is
 * seeded by the question id — PDF, player and grader all see the same order.
 */
class QuestionGrading
{
    public static function isAutoGraded(Question $q): bool
    {
        return in_array($q->type, Question::AUTO_GRADED, true);
    }

    /** Sum of points across the auto-graded questions of a set. */
    public static function autoMax(iterable $questions): int
    {
        $max = 0;
        foreach ($questions as $q) {
            if (self::isAutoGraded($q)) {
                $max += $q->points;
            }
        }

        return $max;
    }

    /** The correct option index for choice questions (mcq / true_false). */
    public static function correctIndex(Question $q): ?int
    {
        $index = array_search($q->answer, $q->options ?? [], true);

        return $index === false ? null : $index;
    }

    /** Points earned (0..points, fractional for partial credit). */
    public static function score(Question $q, mixed $answer): float
    {
        return match ($q->type) {
            Question::TYPE_MCQ, Question::TYPE_TRUE_FALSE => self::scoreChoice($q, $answer),
            Question::TYPE_FILL_BLANK => self::scoreFill($q, $answer),
            Question::TYPE_MATCHING => self::scoreMatching($q, $answer),
            Question::TYPE_ORDERING => self::scoreOrdering($q, $answer),
            default => 0.0,
        };
    }

    /** Whole-question correctness for detail views (null when unanswered). */
    public static function isCorrect(Question $q, mixed $answer): ?bool
    {
        if ($answer === null || $answer === '' || $answer === []) {
            return null;
        }

        return self::score($q, $answer) >= (float) $q->points;
    }

    /**
     * A chemistry answer in one written form — \ce{…} unwrapped, subscripts,
     * braces and spaces gone, arrows alike (-> → \rightarrow; <=> ⇌), "·" and
     * "*" alike, Unicode sub/superscripts as digits — or null when it is no
     * formula (an accepted answer must read as one: elements from a capital,
     * optional counts, brackets, a charge, arrows and pluses between).
     */
    public static function chemForm(string $s, bool $any = false): ?string
    {
        $t = trim(strip_tags(str_replace(['$', '`'], '', $s)));
        $isCe = (bool) preg_match('/\\\\ce\s*\{/', $t);
        $t = preg_replace('/\\\\ce\s*\{([\s\S]*)\}/u', '$1', $t) ?? $t;
        $t = strtr($t, ['₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4', '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
            '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4', '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9', '⁺' => '+', '⁻' => '-',
            '→' => '>', '⇌' => '=', '·' => '.', '*' => '.', '\\rightarrow' => '>', '\\rightleftharpoons' => '=', '\\mathrm' => '', '\\cdot' => '.']);
        $t = str_replace(['<=>', '->'], ['=', '>'], $t);
        $t = preg_replace('/[\s_^{}]+/u', '', $t) ?? $t;
        if ($any) {
            return $t;
        }
        // Each side's terms: an optional coefficient, then elements, brackets, counts, a charge, a state.
        $term = '(\d+)?(?:[A-Z][a-z]?\d*|\([A-Za-z0-9]+\)\d*|\[[A-Za-z0-9()]+\]\d*)+(?:\d*[+-])?(?:\((?:aq|g|s|l)\))?(?:[>v])?';
        $ok = preg_match('/^'.$term.'(?:[+.=>]'.$term.')*$/u', $t) === 1;

        return $ok && ($isCe || preg_match('/[A-Z]/', $t)) && ! preg_match('/^[A-Z]$/', $t) ? $t : null;
    }

    /** Case/whitespace-insensitive text equality for fill-in-the-blank. */
    public static function normalizeText(string $s): string
    {
        // Backticks are how code is marked up, never part of a typed answer.
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace('`', '', $s)) ?? $s));
    }

    /**
     * Per-type view data shared by the teacher's submission detail and the
     * student's result page: what was chosen, what was right, what it earned.
     */
    public static function detailFields(Question $q, mixed $answer): array
    {
        $auto = self::isAutoGraded($q);
        $fields = [
            'passage' => $q->passage,
            'figure' => $q->figure,
            'option_figures' => $q->option_figures,
            'answer_figure' => $q->answer_figure,
            'meta' => $q->meta,
            'left' => [],
            'student_list' => null,
            'correct_list' => null,
            'student_index' => null,
            'student_text' => null,
            'correct_index' => null,
            'earned' => $auto ? self::score($q, $answer) : null,
            'is_correct' => $auto ? self::isCorrect($q, $answer) : null,
        ];

        switch ($q->type) {
            case Question::TYPE_MCQ:
            case Question::TYPE_TRUE_FALSE:
                $fields['correct_index'] = self::correctIndex($q);
                $fields['student_index'] = is_numeric($answer) ? (int) $answer : null;
                break;

            case Question::TYPE_FILL_BLANK:
            case Question::TYPE_OPEN:
                $fields['student_text'] = is_string($answer) ? $answer : null;
                break;

            case Question::TYPE_MATCHING:
                $pairs = $q->options ?? [];
                $shuffle = $q->shuffledIndexes(count($pairs));
                $fields['left'] = array_map(fn ($p) => $p['l'] ?? '', $pairs);
                $fields['correct_list'] = array_map(fn ($p) => $p['r'] ?? '', $pairs);
                if (is_array($answer)) {
                    $fields['student_list'] = array_map(
                        function ($display) use ($pairs, $shuffle) {
                            $canonical = is_numeric($display) ? ($shuffle[(int) $display] ?? null) : null;

                            return $canonical !== null ? ($pairs[$canonical]['r'] ?? '') : null;
                        },
                        array_values($answer),
                    );
                }
                break;

            case Question::TYPE_ORDERING:
                $items = $q->options ?? [];
                $shuffle = $q->shuffledIndexes(count($items));
                $fields['correct_list'] = $items;
                if (is_array($answer)) {
                    $fields['student_list'] = array_map(
                        function ($display) use ($items, $shuffle) {
                            $canonical = is_numeric($display) ? ($shuffle[(int) $display] ?? null) : null;

                            return $canonical !== null ? ($items[$canonical] ?? '') : null;
                        },
                        array_values($answer),
                    );
                }
                break;
        }

        return $fields;
    }

    private static function scoreChoice(Question $q, mixed $answer): float
    {
        if ($answer === null || ! is_numeric($answer)) {
            return 0.0;
        }

        return (int) $answer === self::correctIndex($q) ? (float) $q->points : 0.0;
    }

    private static function scoreFill(Question $q, mixed $answer): float
    {
        if (! is_string($answer) || trim($answer) === '') {
            return 0.0;
        }

        // Notes written on the stave, the piano or the guitar: the same notes as the key.
        if (in_array($mode = $q->meta['music_input'] ?? null, MusicMath::INPUTS, true)) {
            return MusicMath::same($mode, $answer, (string) $q->answer) ? (float) $q->points : 0.0;
        }

        $accepted = array_merge([$q->answer], (array) ($q->meta['accept'] ?? []));

        foreach ($accepted as $ok) {
            if (is_string($ok) && $ok !== '' && self::sameAnswer($answer, $ok)) {
                return (float) $q->points;
            }
        }

        return 0.0;
    }

    /**
     * A typed answer against one accepted answer: equal as text, or equal as
     * maths once the notation is set aside. The key is often written in LaTeX
     * ("$x^2$", "$\frac{1}{2}$") while a student types "x^2", "x²", "1/2".
     */
    public static function sameAnswer(string $given, string $accepted): bool
    {
        // A chemical formula or equation: compared as one, letter case kept (CO is not Co).
        if (($chem = self::chemForm($accepted)) !== null) {
            return self::chemForm($given, true) === $chem;
        }
        if (self::normalizeText($given) === self::normalizeText($accepted)) {
            return true;
        }
        $g = self::normalizeMath($given);
        $a = self::normalizeMath($accepted);
        if ($g === '' || $a === '') {
            return false;
        }

        // "x = 5" for a key of "5" (and the other way round) — but never
        // "y = 5" for a key of "x = 5".
        $bare = fn (string $s) => preg_replace('/^[a-zα-ω]=(?=.)/u', '', $s) ?? $s;

        if ($g === $a || $bare($g) === $a || $g === $bare($a)) {
            return true;
        }

        // A matrix: the key in LaTeX or [[…]], typed as [[1,2],[3,4]],
        // "1 2; 3 4" or row by row — equal cell by cell (1/2 = 0,5).
        $key = MatrixMath::parse($accepted);

        return $key !== null && MatrixMath::parse($given) === $key;
    }

    /**
     * One plain spelling for a short mathematical answer: no $…$, no HTML, no
     * LaTeX commands, no spaces; fractions as a/b, roots as √, powers as ^n,
     * ×/·/* between factors dropped, a decimal comma as a point.
     */
    public static function normalizeMath(string $s): string
    {
        $s = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p><p>'], ' ', $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(['$', '`', '\\(', '\\)', '\\[', '\\]'], '', $s);
        $s = str_replace(["\u{00A0}", '\\,', '\\;', '\\!', '\\ ', '\\left', '\\right', '\\displaystyle'], ' ', $s);

        // \frac{a}{b}, \dfrac, \tfrac → (a)/(b); \sqrt[n]{x} → n√(x); \sqrt{x} → √(x).
        for ($i = 0; $i < 5; $i++) {
            $s = preg_replace('/\\\\[dt]?frac\s*\{([^{}]*)\}\s*\{([^{}]*)\}/u', '($1)/($2)', $s) ?? $s;
            $s = preg_replace('/\\\\sqrt\s*\[([^\]]*)\]\s*\{([^{}]*)\}/u', '$1√($2)', $s) ?? $s;
            $s = preg_replace('/\\\\sqrt\s*\{([^{}]*)\}/u', '√($1)', $s) ?? $s;
        }
        $s = preg_replace('/\\\\sqrt\s*(\w)/u', '√$1', $s) ?? $s;
        $s = preg_replace('/\bsqrt\s*\(/iu', '√(', $s) ?? $s;

        $s = strtr($s, [
            '\\cdot' => '*', '\\times' => '*', '\\div' => '/', '\\pi' => 'π', '\\infty' => '∞',
            '\\le' => '≤', '\\leq' => '≤', '\\ge' => '≥', '\\geq' => '≥', '\\ne' => '≠', '\\neq' => '≠',
            '\\pm' => '±', '\\circ' => '°', '\\degree' => '°', '\\%' => '%',
            '×' => '*', '·' => '*', '⋅' => '*', '÷' => '/', '−' => '-', '–' => '-', '∶' => ':',
            '<=' => '≤', '>=' => '≥', '!=' => '≠', '**' => '^',
            '⁰' => '^0', '¹' => '^1', '²' => '^2', '³' => '^3', '⁴' => '^4', '⁵' => '^5', '⁶' => '^6', '⁷' => '^7', '⁸' => '^8', '⁹' => '^9',
            '½' => '1/2', '⅓' => '1/3', '¼' => '1/4', '¾' => '3/4',
        ]);
        // Remaining LaTeX words (\sin, \alpha…) lose their backslash.
        $s = preg_replace('/\\\\([a-zA-Z]+)/u', '$1', $s) ?? $s;
        $s = str_replace(['{', '}'], ['(', ')'], $s);

        $s = mb_strtolower(preg_replace('/\s+/u', '', $s) ?? $s);
        $s = preg_replace('/(?<=\d),(?=\d)/u', '.', $s) ?? $s;   // 3,5 = 3.5
        $s = preg_replace('/\^\((\w+)\)/u', '^$1', $s) ?? $s;   // x^(2) = x^2
        $s = preg_replace('/\^\(?°\)?/u', '°', $s) ?? $s;          // 90^\circ = 90°

        // Brackets around a single token: (1)/(2) = 1/2, √(x) = √x.
        for ($i = 0; $i < 5; $i++) {
            $s = preg_replace('/\(([\p{L}\p{N}.π∞]+)\)/u', '$1', $s) ?? $s;
        }
        // A multiplication sign next to a letter, root or bracket is implied: 2*x = 2x.
        $s = preg_replace('/\*(?=[\p{L}π√(])|(?<=[\p{L}π)])\*/u', '', $s) ?? $s;
        // A trailing full stop is punctuation, not part of the answer.
        $s = rtrim($s, '.');

        return $s;
    }

    private static function scoreMatching(Question $q, mixed $answer): float
    {
        $pairs = $q->options ?? [];
        $count = count($pairs);
        if ($count === 0 || ! is_array($answer)) {
            return 0.0;
        }

        $shuffle = $q->shuffledIndexes($count); // display pos => canonical index
        $correct = 0;
        foreach (array_values($answer) as $left => $display) {
            if ($left >= $count || ! is_numeric($display)) {
                continue;
            }
            $canonical = $shuffle[(int) $display] ?? -1;
            if ($canonical === $left) {
                $correct++;
            }
        }

        return round($correct / $count * $q->points, 2);
    }

    private static function scoreOrdering(Question $q, mixed $answer): float
    {
        $items = $q->options ?? [];
        $count = count($items);
        if ($count === 0 || ! is_array($answer) || count($answer) !== $count) {
            return 0.0;
        }

        $shuffle = $q->shuffledIndexes($count);
        $correct = 0;
        foreach (array_values($answer) as $position => $display) {
            if (! is_numeric($display)) {
                continue;
            }
            $canonical = $shuffle[(int) $display] ?? -1;
            if ($canonical === $position) {
                $correct++;
            }
        }

        return round($correct / $count * $q->points, 2);
    }
}
