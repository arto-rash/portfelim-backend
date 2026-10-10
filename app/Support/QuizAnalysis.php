<?php

namespace App\Support;

use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use Illuminate\Support\Collection;

/**
 * What a quiz's results say, beyond the list of names: how the class did,
 * which questions were too hard or too easy, which wrong choice most students
 * fell for, which questions look broken (strong students got them wrong more
 * often than weak ones), which skills are weak, whether the variants were
 * equally hard.
 *
 * Questions are counted per variant (variants are different questions);
 * skills and the summary across all. Open questions count once graded (by
 * the teacher, or the AI), and are left out of a question's numbers until then.
 */
final class QuizAnalysis
{
    /** At least this many answers before a question is called too hard, too easy or suspicious. */
    private const MIN_FOR_FLAGS = 5;

    /**
     * Auto-graded scores again from the questions as they are now: a key the
     * teacher corrected after the quiz counts for everyone who took it.
     *
     * @param  Collection<int, QuizSubmission>  $submissions  submitted, with questionSet.questions
     */
    public static function regrade(Collection $submissions): void
    {
        foreach ($submissions as $sub) {
            $answers = $sub->answers ?? [];
            $score = 0.0;
            $max = 0;
            foreach ($sub->questionSet->questions as $q) {
                if (QuestionGrading::isAutoGraded($q)) {
                    $max += $q->points;
                    $score += QuestionGrading::score($q, $answers[$q->id] ?? null);
                }
            }
            $score = round($score, 2);
            if (abs($score - (float) $sub->score) > 0.001 || $max !== (int) $sub->max_score) {
                $sub->forceFill(['score' => $score, 'max_score' => $max])->save();
            }
        }
    }

    /** @return array<string, mixed> */
    public static function of(Quiz $quiz): array
    {
        /** @var Collection<int, QuizSubmission> $subs */
        $subs = $quiz->submissions()->whereNotNull('submitted_at')->with('questionSet.questions')->get();
        self::regrade($subs);

        // Each student's share of the points, the measure everything else is ranked by.
        $share = [];
        foreach ($subs as $sub) {
            $t = $sub->totals();
            $share[$sub->id] = $t['total_max'] > 0 ? $t['total'] / $t['total_max'] : 0.0;
        }

        $variants = $subs->groupBy('question_set_id')->map(function (Collection $group) use ($share) {
            /** @var QuestionSet $set */
            $set = $group->first()->questionSet;
            // The language inline code is coloured in (the screen has only prompts and choices to go by).
            $codeLangs = CodeLanguage::forQuestions($set->questions);

            return [
                'question_set_id' => $set->id,
                'variant_number' => $set->variant_number,
                'submissions' => $group->count(),
                'average' => self::pct(collect($group)->avg(fn ($s) => $share[$s->id])),
                'questions' => $set->questions->map(fn (Question $q, $k) => [...self::question($q, $group, $share), 'code_lang' => $codeLangs[$k] ?? null])->values(),
            ];
        })->sortBy('variant_number')->values();

        $percents = array_map(fn ($v) => $v * 100, array_values($share));
        sort($percents);
        $durations = $subs->map(fn ($s) => $s->submitted_at->diffInSeconds($s->created_at, true))->filter(fn ($d) => $d > 0)->sort()->values();

        return [
            'summary' => [
                'submitted' => $subs->count(),
                'started' => $quiz->submissions()->count(),
                'average' => $percents ? round(array_sum($percents) / count($percents), 1) : null,
                'median' => self::median($percents),
                'highest' => $percents ? round(max($percents), 1) : null,
                'lowest' => $percents ? round(min($percents), 1) : null,
                'median_seconds' => $durations->isEmpty() ? null : (int) self::median($durations->all()),
                // How many students in each tenth: 0–9 %, 10–19 % … 90–100 %.
                'distribution' => array_values(array_reduce($percents, function ($bins, $p) {
                    $bins[min(9, intdiv((int) floor($p), 10))]++;

                    return $bins;
                }, array_fill(0, 10, 0))),
            ],
            'variants' => $variants,
            'skills' => self::skills($variants),
        ];
    }

    /**
     * One question's numbers across the students who had it.
     *
     * @param  Collection<int, QuizSubmission>  $group
     * @param  array<int, float>  $share
     * @return array<string, mixed>
     */
    private static function question(Question $q, Collection $group, array $share): array
    {
        $auto = QuestionGrading::isAutoGraded($q);
        $earned = []; // submission id => fraction of the question's points
        $choices = in_array($q->type, [Question::TYPE_MCQ, Question::TYPE_TRUE_FALSE], true) ? array_fill(0, count($q->options ?? []), 0) : null;
        $blank = 0;

        foreach ($group as $sub) {
            $answer = ($sub->answers ?? [])[$q->id] ?? null;
            $empty = $answer === null || $answer === '' || $answer === [];
            if ($empty) {
                $blank++;
            }
            if ($choices !== null && is_numeric($answer) && array_key_exists((int) $answer, $choices)) {
                $choices[(int) $answer]++;
            }
            if ($auto) {
                $earned[$sub->id] = $q->points > 0 ? QuestionGrading::score($q, $answer) / $q->points : 0.0;
            } else {
                $grades = $sub->effectiveGrades();
                if (array_key_exists($q->id, $grades)) {
                    $earned[$sub->id] = $q->points > 0 ? $grades[$q->id] / $q->points : 0.0;
                }
            }
        }

        $n = count($earned);
        $correct = $n ? array_sum($earned) / $n : null;
        $discrimination = self::discrimination($earned, $share);
        $correctIndex = $choices !== null ? QuestionGrading::correctIndex($q) : null;

        // The wrong choice most students fell for, when it took a real share.
        $trap = null;
        if ($choices !== null && $n > 0) {
            $wrong = $choices;
            if ($correctIndex !== null) {
                unset($wrong[$correctIndex]);
            }
            if ($wrong !== []) {
                $top = array_keys($wrong, max($wrong), true)[0];
                $trap = $wrong[$top] >= max(2, 0.25 * $n) ? $top : null;
            }
        }

        $flags = [];
        if ($n >= self::MIN_FOR_FLAGS && $correct !== null) {
            if ($correct < 0.3) {
                $flags[] = 'hard';
            }
            if ($correct > 0.9) {
                $flags[] = 'easy';
            }
            if ($discrimination !== null && $discrimination < 0) {
                $flags[] = 'suspicious';
            }
        }

        return [
            'id' => $q->id,
            'position' => $q->position,
            'type' => $q->type,
            'prompt' => $q->prompt,
            'options' => $choices !== null ? ($q->options ?? []) : null,
            'points' => $q->points,
            'skill' => is_string($q->meta['skill'] ?? null) ? $q->meta['skill'] : null,
            'answered' => $n,
            'blank' => $blank,
            'correct' => $correct === null ? null : self::pct($correct),
            'choices' => $choices,
            'correct_index' => $correctIndex,
            'trap' => $trap,
            'discrimination' => $discrimination === null ? null : round($discrimination, 2),
            'flags' => $flags,
        ];
    }

    /**
     * How much better the strongest students did on a question than the
     * weakest: the top 27 % by score against the bottom 27 %, from -1 to 1.
     * Below zero, strong students got it wrong more often — usually a wrong
     * key or a misleading question.
     *
     * @param  array<int, float>  $earned  submission id => fraction earned on this question
     * @param  array<int, float>  $share  submission id => share of all points
     */
    private static function discrimination(array $earned, array $share): ?float
    {
        if (count($earned) < self::MIN_FOR_FLAGS) {
            return null;
        }
        $ids = array_keys($earned);
        usort($ids, fn ($a, $b) => $share[$b] <=> $share[$a]);
        $k = max(1, (int) round(count($ids) * 0.27));
        $top = array_slice($ids, 0, $k);
        $bottom = array_slice($ids, -$k);
        $avg = fn (array $set) => array_sum(array_map(fn ($id) => $earned[$id], $set)) / count($set);

        return $avg($top) - $avg($bottom);
    }

    /**
     * Skills (the generator's meta.skill on each question) by how much of
     * their points the class earned, weakest first.
     *
     * @param  Collection<int, array<string, mixed>>  $variants
     * @return list<array{skill: string, correct: float, questions: int}>
     */
    private static function skills(Collection $variants): array
    {
        $by = [];
        foreach ($variants as $v) {
            foreach ($v['questions'] as $q) {
                if ($q['skill'] === null || $q['correct'] === null) {
                    continue;
                }
                $key = mb_strtolower(trim($q['skill']));
                $by[$key] ??= ['skill' => trim($q['skill']), 'sum' => 0.0, 'weight' => 0, 'questions' => 0];
                $by[$key]['sum'] += $q['correct'] * $q['answered'];
                $by[$key]['weight'] += $q['answered'];
                $by[$key]['questions']++;
            }
        }
        $out = array_map(fn ($s) => ['skill' => $s['skill'], 'correct' => round($s['sum'] / max(1, $s['weight']), 1), 'questions' => $s['questions']], array_values($by));
        usort($out, fn ($a, $b) => $a['correct'] <=> $b['correct']);

        return $out;
    }

    private static function pct(?float $fraction): ?float
    {
        return $fraction === null ? null : round($fraction * 100, 1);
    }

    /** @param  list<float|int>  $sorted */
    private static function median(array $sorted): ?float
    {
        $n = count($sorted);
        if ($n === 0) {
            return null;
        }
        sort($sorted);

        return round($n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2, 1);
    }
}
