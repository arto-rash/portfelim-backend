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

        $given = self::normalizeText($answer);
        $accepted = array_merge([$q->answer], (array) ($q->meta['accept'] ?? []));

        foreach ($accepted as $ok) {
            if (is_string($ok) && $ok !== '' && self::normalizeText($ok) === $given) {
                return (float) $q->points;
            }
        }

        return 0.0;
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
