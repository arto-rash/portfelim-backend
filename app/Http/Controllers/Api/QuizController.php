<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class QuizController extends Controller
{
    /** Share an exam group as a student quiz (returns its code). Idempotent per group. */
    public function share(Request $request, string $group): JsonResponse
    {
        $data = $request->validate([
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:'.(60 * 24 * 60)], // ≤ 60 days
            'expires_at' => ['nullable', 'date'], // exact date/time picked by the teacher
        ]);

        $set = $request->user()->questionSets()->where('group_id', $group)->firstOrFail();

        $quiz = Quiz::firstOrCreate(
            ['user_id' => $request->user()->id, 'group_id' => $group],
            ['title' => $set->title, 'code' => $this->uniqueCode(), 'is_open' => true],
        );

        // The share dialog sends either an exact datetime or a duration (null = never).
        $expiresAt = ! empty($data['expires_at'])
            ? Carbon::parse($data['expires_at'])
            : (! empty($data['expires_in_minutes']) ? now()->addMinutes((int) $data['expires_in_minutes']) : null);

        $quiz->update(['expires_at' => $expiresAt]);

        return response()->json($quiz);
    }

    /** Full per-question breakdown of one submission (teacher-only; includes answers). */
    public function submission(Request $request, int $quizId, int $submissionId): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($quizId);
        $submission = $quiz->submissions()->with('questionSet.questions')->findOrFail($submissionId);
        $answers = $submission->answers ?? [];
        $grades = $submission->grades ?? [];

        $questions = $submission->questionSet->questions->map(function ($q) use ($answers, $grades) {
            $options = $q->options ?? [];
            $correctIndex = array_search($q->answer, $options, true);
            $studentVal = $answers[$q->id] ?? null;

            return [
                'id' => $q->id,
                'type' => $q->type,
                'prompt' => $q->prompt,
                'options' => $options,
                'points' => $q->points,
                'correct_index' => $correctIndex === false ? null : $correctIndex,
                'correct_answer' => $q->answer,
                'explanation' => $q->explanation,
                'student_index' => $q->type === 'mcq' && $studentVal !== null ? (int) $studentVal : null,
                'student_text' => $q->type === 'open' && is_string($studentVal) ? $studentVal : null,
                'is_correct' => $q->type === 'mcq' ? ($studentVal !== null && (int) $studentVal === $correctIndex) : null,
                'awarded' => $q->type === 'open' && array_key_exists($q->id, $grades) ? (int) $grades[$q->id] : null,
            ];
        })->values();

        return response()->json([
            'id' => $submission->id,
            'student_name' => $submission->student_name,
            'score' => $submission->score,
            'max_score' => $submission->max_score,
            'submitted_at' => $submission->submitted_at,
            'questions' => $questions,
        ] + $this->totals($submission));
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $request->user()->quizzes()->withCount('submissions')->latest()->get(),
        );
    }

    public function results(Request $request, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()
            ->with(['submissions' => fn ($q) => $q->whereNotNull('submitted_at')
                ->latest('submitted_at')
                ->with('questionSet.questions')])
            ->findOrFail($id);

        $quiz->submissions->each(function (QuizSubmission $sub) {
            foreach ($this->totals($sub) as $k => $v) {
                $sub->setAttribute($k, $v);
            }
            $sub->unsetRelation('questionSet'); // keep the list lean (no questions/answers)
        });

        return response()->json($quiz);
    }

    /** Save the teacher's manual grades for the open questions of one submission. */
    public function gradeSubmission(Request $request, int $quizId, int $submissionId): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($quizId);
        $submission = $quiz->submissions()->with('questionSet.questions')->findOrFail($submissionId);

        $data = $request->validate([
            'grades' => ['required', 'array'],
            'grades.*' => ['nullable', 'numeric', 'min:0'], // partial credit can be fractional (e.g. 2.5)
        ]);

        // Accept grades only for OPEN questions in this variant, clamped to max points.
        $openPoints = $submission->questionSet->questions->where('type', 'open')->pluck('points', 'id');

        $grades = [];
        foreach ($data['grades'] as $qid => $pts) {
            if ($pts !== null && $openPoints->has((int) $qid)) {
                $grades[(int) $qid] = min((float) $pts, (float) $openPoints[(int) $qid]);
            }
        }

        $submission->update(['grades' => $grades]);

        return response()->json(['grades' => $grades] + $this->totals($submission));
    }

    /** Combined score = MCQ auto + teacher-awarded open points, and the full max. */
    private function totals(QuizSubmission $sub): array
    {
        $grades = $sub->grades ?? [];
        $open = $sub->questionSet->questions->where('type', 'open');

        $openMax = 0;
        $openAwarded = 0.0;
        foreach ($open as $q) {
            $openMax += $q->points;
            $openAwarded += (float) ($grades[$q->id] ?? 0);
        }

        return [
            'total' => round($sub->score + $openAwarded, 2),
            'total_max' => $sub->max_score + $openMax,
            'fully_graded' => $open->every(fn ($q) => array_key_exists($q->id, $grades)),
        ];
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($id);
        $data = $request->validate(['is_open' => ['required', 'boolean']]);
        $quiz->update($data);

        return response()->json($quiz);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->quizzes()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function uniqueCode(): string
    {
        // Unambiguous alphabet (no 0/O/1/I).
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (Quiz::where('code', $code)->exists());

        return $code;
    }
}
