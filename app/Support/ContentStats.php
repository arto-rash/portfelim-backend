<?php

namespace App\Support;

use App\Models\Material;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What teachers have made, counted the way a person would count it.
 *
 * An exam is one `group_id` with its variants as rows — counting rows made
 * one exam with five variants read as five exams. Rows from before variants
 * existed have no group and are an exam each. Homework sets (purpose
 * homework) are counted apart from exams, and shared online tests apart from
 * class homework. Plain SQL that Postgres and SQLite read alike.
 */
final class ContentStats
{
    /** One key per exam: its group, or the row itself for ungrouped ones. */
    private const EXAM_KEY = "coalesce(cast(group_id as text), 'set-' || cast(id as text))";

    /**
     * @return array{exams: int, exam_variants: int, questions: int, refined: int, failed: int, homework_sets: int, shared_tests: int, homework: int, submissions: int, materials: int}
     */
    public static function for(?int $userId = null): array
    {
        $exams = self::sets($userId)->where('purpose', QuestionSet::PURPOSE_EXAM)
            ->selectRaw('count(distinct '.self::EXAM_KEY.') as exams, count(*) as variants, count(refine_instruction) as refined, '
                ."sum(case when status = 'failed' then 1 else 0 end) as failed")
            ->first();

        $quizzes = Quiz::query()
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))
            ->selectRaw("sum(case when kind = 'exam' then 1 else 0 end) as shared, sum(case when kind = 'homework' then 1 else 0 end) as homework")
            ->first();

        return [
            'exams' => (int) $exams->exams,
            'exam_variants' => (int) $exams->variants,
            'questions' => Question::whereIn('question_set_id', self::sets($userId)->where('purpose', QuestionSet::PURPOSE_EXAM)->select('id'))->count(),
            'refined' => (int) $exams->refined,
            'failed' => (int) $exams->failed,
            'homework_sets' => (int) self::sets($userId)->where('purpose', QuestionSet::PURPOSE_HOMEWORK)
                ->selectRaw('count(distinct '.self::EXAM_KEY.') as n')->value('n'),
            'shared_tests' => (int) $quizzes->shared,
            'homework' => (int) $quizzes->homework,
            'submissions' => QuizSubmission::whereIn('quiz_id', Quiz::query()
                ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))->select('id'))->count(),
            'materials' => Material::query()->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))->count(),
        ];
    }

    /** Exams (not variants) made since $since, across the platform. */
    public static function examsSince(Carbon $since): int
    {
        return (int) QuestionSet::where('purpose', QuestionSet::PURPOSE_EXAM)
            ->where('created_at', '>=', $since)
            ->selectRaw('count(distinct '.self::EXAM_KEY.') as n')->value('n');
    }

    /**
     * Exams and variants per user, for a page of the user list.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{exams: int, variants: int}>
     */
    public static function examsByUser(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return QuestionSet::whereIn('user_id', $userIds)
            ->where('purpose', QuestionSet::PURPOSE_EXAM)
            ->selectRaw('user_id, count(distinct '.self::EXAM_KEY.') as exams, count(*) as variants')
            ->groupBy('user_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->user_id => ['exams' => (int) $row->exams, 'variants' => (int) $row->variants]])
            ->all();
    }

    private static function sets(?int $userId): Builder
    {
        return QuestionSet::query()->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId));
    }
}
