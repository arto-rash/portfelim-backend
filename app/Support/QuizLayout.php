<?php

namespace App\Support;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use Illuminate\Support\Collection;

/**
 * The order one student sees an online quiz in: questions and multiple-choice
 * options shuffled for that student, when the teacher asks for it. Stored on
 * the submission ("layout"), so a resumed attempt looks the same and the
 * answers can be put back in the question's own order on submit — everything
 * after that (grading, reports, AI grading) sees canonical answers only.
 *
 *   layout = { order?: int[] (question ids), options?: { qid: int[] } }
 *   options[qid][display position] = canonical option index
 *
 * Printed tests and answer keys keep the stored order; only the online
 * player is shuffled.
 */
final class QuizLayout
{
    /** Options that only make sense where they stand ("All of the above") stay last. */
    private const PINNED = '/(*UCP)\b(hamısı|heç biri|all of the above|none of the above|both|все перечисленные|ничего из перечисленного|ни один|оба)\b/iu';

    /** @return array{order?: list<int>, options?: array<int, list<int>>}|null */
    public static function make(Quiz $quiz, QuestionSet $set): ?array
    {
        $layout = [];

        if ($quiz->shuffle_options) {
            $options = [];
            foreach ($set->questions as $q) {
                if ($q->type === Question::TYPE_MCQ && count($q->options ?? []) > 2) {
                    $options[$q->id] = self::shuffleOptions($q->options);
                }
            }
            if ($options !== []) {
                $layout['options'] = $options;
            }
        }

        if ($quiz->shuffle_questions && $set->questions->count() > 1) {
            $layout['order'] = self::shuffleQuestions($set->questions);
        }

        return $layout === [] ? null : $layout;
    }

    /**
     * The questions in the student's order, MCQ options (and their figures)
     * in the student's order.
     *
     * @param  Collection<int, array<string, mixed>>  $payload  one entry per question, with 'id'
     * @return Collection<int, array<string, mixed>>
     */
    public static function apply(Collection $payload, ?array $layout): Collection
    {
        if (! $layout) {
            return $payload;
        }
        $options = $layout['options'] ?? [];
        $payload = $payload->map(function (array $q) use ($options) {
            $perm = $options[$q['id']] ?? null;
            if (! is_array($perm) || count($perm) !== count($q['options'] ?? [])) {
                return $q;
            }
            $q['options'] = array_map(fn ($i) => $q['options'][$i] ?? '', $perm);
            if (is_array($q['option_figures'] ?? null)) {
                $q['option_figures'] = array_map(fn ($i) => $q['option_figures'][$i] ?? null, $perm);
            }

            return $q;
        });

        $order = $layout['order'] ?? null;
        if (is_array($order)) {
            $rank = array_flip($order);
            $payload = $payload->sortBy(fn ($q) => $rank[$q['id']] ?? PHP_INT_MAX)->values();
        }

        return $payload;
    }

    /**
     * The student's answers with every shuffled choice put back to the
     * question's own option index.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array<int|string, mixed>
     */
    public static function toCanonical(array $answers, ?array $layout): array
    {
        foreach ($layout['options'] ?? [] as $qid => $perm) {
            $given = $answers[$qid] ?? null;
            if (is_numeric($given) && is_array($perm) && array_key_exists((int) $given, $perm)) {
                $answers[$qid] = $perm[(int) $given];
            }
        }

        return $answers;
    }

    /** @return list<int> */
    private static function shuffleOptions(array $options): array
    {
        $free = [];
        $pinned = [];
        foreach (array_values($options) as $i => $text) {
            if (is_string($text) && preg_match(self::PINNED, $text)) {
                $pinned[] = $i;
            } else {
                $free[] = $i;
            }
        }
        // A different order from the printed one whenever there is one to have.
        $original = $free;
        for ($tries = 0; $tries < 5; $tries++) {
            shuffle($free);
            if ($free !== $original || count($free) < 2) {
                break;
            }
        }

        return [...$free, ...$pinned];
    }

    /**
     * Questions in a random order; questions on the same reading passage stay
     * together and in their own order.
     *
     * @param  Collection<int, Question>  $questions
     * @return list<int>
     */
    private static function shuffleQuestions(Collection $questions): array
    {
        $blocks = [];
        $last = null;
        foreach ($questions as $q) {
            $passage = trim((string) $q->passage);
            if ($passage !== '' && $passage === $last && $blocks !== []) {
                $blocks[count($blocks) - 1][] = $q->id;
            } else {
                $blocks[] = [$q->id];
            }
            $last = $passage !== '' ? $passage : null;
        }
        shuffle($blocks);

        return array_merge(...$blocks);
    }
}
