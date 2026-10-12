<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GradeOpenAnswersJob;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Support\CodeLanguage;
use App\Support\LocalTime;
use App\Support\QuestionGrading;
use App\Support\QuizAnalysis;
use App\Support\QuizExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class QuizController extends Controller
{
    /**
     * Share an exam group as an assignment — to a CLASS (members only, no
     * password by default) or as a public LINK (password by default).
     * Idempotent per (group, audience): one share per class + one link share.
     */
    public function share(Request $request, string $group): JsonResponse
    {
        $data = $request->validate([
            'classroom_id' => ['nullable', 'integer'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:'.(60 * 24 * 60)], // ≤ 60 days
            'expires_at' => ['nullable', 'date'], // exact date/time picked by the teacher
            'opens_at' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'], // ≤ 10 hours
            'password_required' => ['nullable', 'boolean'],
            'show_results' => ['nullable', 'boolean'],
            'ai_grading' => ['nullable', 'boolean'],
            'shuffle_options' => ['nullable', 'boolean'],
            'shuffle_questions' => ['nullable', 'boolean'],
            'one_attempt' => ['nullable', 'boolean'],
            'fullscreen' => ['nullable', 'boolean'],
        ]);

        $set = $request->user()->questionSets()->where('group_id', $group)->firstOrFail();

        $classroom = ! empty($data['classroom_id'])
            ? $request->user()->classrooms()->findOrFail($data['classroom_id'])
            : null;

        $quiz = Quiz::firstOrCreate(
            [
                'user_id' => $request->user()->id,
                'group_id' => $group,
                'classroom_id' => $classroom?->id,
            ],
            [
                'title' => $set->title,
                'kind' => $set->purpose ?? Quiz::KIND_EXAM,
                'code' => $this->uniqueCode(),
                'is_open' => true,
                // Class members are already known — no password unless asked.
                'password_required' => $classroom === null,
                // Each student sees the choices in their own order unless the teacher turns it off.
                'shuffle_options' => true,
            ],
        );

        // The share dialog sends either an exact datetime or a duration (null = never).
        $expiresAt = ! empty($data['expires_at'])
            ? LocalTime::parse($data['expires_at'])
            : (! empty($data['expires_in_minutes']) ? now()->addMinutes((int) $data['expires_in_minutes']) : null);

        $quiz->update([
            'expires_at' => $expiresAt,
            'opens_at' => LocalTime::parse($data['opens_at'] ?? null),
            'duration_minutes' => $data['duration_minutes'] ?? null,
            ...(array_key_exists('password_required', $data) && $data['password_required'] !== null
                ? ['password_required' => (bool) $data['password_required']]
                : []),
            ...(array_key_exists('show_results', $data) && $data['show_results'] !== null
                ? ['show_results' => (bool) $data['show_results']]
                : []),
            ...(array_key_exists('ai_grading', $data) && $data['ai_grading'] !== null
                ? ['ai_grading' => (bool) $data['ai_grading']]
                : []),
            ...collect(['shuffle_options', 'shuffle_questions', 'one_attempt', 'fullscreen'])
                ->filter(fn ($k) => ($data[$k] ?? null) !== null)
                ->mapWithKeys(fn ($k) => [$k => (bool) $data[$k]])
                ->all(),
        ]);

        return response()->json($quiz->load('classroom:id,name'));
    }

    /** Full per-question breakdown of one submission (teacher-only; includes answers). */
    public function submission(Request $request, int $quizId, int $submissionId): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($quizId);
        $submission = $quiz->submissions()->with('questionSet.questions')->findOrFail($submissionId);
        $answers = $submission->answers ?? [];
        $grades = $submission->grades ?? [];
        $aiGrades = $submission->ai_grades ?? [];
        $aiFeedback = $submission->ai_feedback ?? [];
        $effective = $submission->effectiveGrades();

        // The language inline code is coloured in, as in the editor (the passages are not sent).
        $codeLangs = CodeLanguage::forQuestions($submission->questionSet->questions);

        $questions = $submission->questionSet->questions->map(function ($q, $k) use ($answers, $grades, $aiGrades, $aiFeedback, $effective, $codeLangs) {
            $studentVal = $answers[$q->id] ?? null;
            $isOpen = $q->type === 'open';

            return [
                'id' => $q->id,
                'type' => $q->type,
                'prompt' => $q->prompt,
                'options' => $q->options ?? [],
                'points' => $q->points,
                'correct_answer' => $q->answer,
                'explanation' => $q->explanation,
                'code_lang' => $codeLangs[$k] ?? null,
                // Per-type view fields: correct/student indexes, texts, lists,
                // earned points and correctness for every auto-graded type.
                ...QuestionGrading::detailFields($q, $studentVal),
                // Teacher's own grade (manual), the AI's suggestion, and what counts.
                'awarded' => $isOpen && array_key_exists($q->id, $grades) ? (float) $grades[$q->id] : null,
                'ai_score' => $isOpen && array_key_exists($q->id, $aiGrades) ? (float) $aiGrades[$q->id] : null,
                'ai_feedback' => $isOpen ? ($aiFeedback[$q->id] ?? null) : null,
                'effective' => $isOpen && array_key_exists($q->id, $effective) ? $effective[$q->id] : null,
            ];
        })->values();

        return response()->json([
            'id' => $submission->id,
            'student_name' => $submission->student_name,
            'score' => $submission->score,
            'max_score' => $submission->max_score,
            'submitted_at' => $submission->submitted_at,
            'started_at' => $submission->created_at,
            'integrity' => $submission->integrity,
            'ai_grade_status' => $submission->ai_grade_status,
            'questions' => $questions,
        ] + $this->totals($submission));
    }

    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->quizzes()
            ->with('classroom:id,name')
            ->withCount('submissions')
            ->latest();

        if ($kind = $request->query('kind')) {
            $query->where('kind', $kind);
        }

        return response()->json($query->get());
    }

    /** The class's numbers, question by question (QuizAnalysis). */
    public function analysis(Request $request, int $id): JsonResponse
    {
        return response()->json(QuizAnalysis::of($request->user()->quizzes()->findOrFail($id)));
    }

    /** The results as an Excel file. */
    public function export(Request $request, int $id): BinaryFileResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($id);
        $path = tempnam(sys_get_temp_dir(), 'quiz').'.xlsx';
        QuizExport::xlsx($quiz, $path);
        $name = (Str::slug($quiz->title) ?: 'quiz').'-'.trans('quiz.export.file').'.xlsx';

        return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    public function results(Request $request, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()
            ->with(['submissions' => fn ($q) => $q->whereNotNull('submitted_at')
                ->latest('submitted_at')
                ->with('questionSet.questions')])
            ->findOrFail($id);

        // A key corrected since counts for everyone.
        QuizAnalysis::regrade($quiz->submissions);
        $quiz->submissions->each(function (QuizSubmission $sub) {
            foreach ($this->totals($sub) as $k => $v) {
                $sub->setAttribute($k, $v);
            }
            $sub->unsetRelation('questionSet'); // keep the list lean (no questions/answers)
            $sub->makeHidden(['layout', 'device', 'token']);
        });

        // Who is still writing: started, not handed in, time not up.
        $writing = $quiz->submissions()->whereNull('submitted_at')->latest()->get()
            ->filter(function (QuizSubmission $sub) use ($quiz) {
                $end = $quiz->duration_minutes !== null ? $sub->created_at->copy()->addMinutes($quiz->duration_minutes) : null;
                $end = $quiz->expires_at !== null && ($end === null || $quiz->expires_at->lt($end)) ? $quiz->expires_at : $end;

                return $end === null ? $sub->created_at->gt(now()->subHours(6)) : $end->isFuture();
            })
            ->map(fn (QuizSubmission $sub) => ['id' => $sub->id, 'student_name' => $sub->student_name, 'started_at' => $sub->created_at])
            ->values();

        return response()->json([...$quiz->toArray(), 'writing' => $writing]);
    }

    /** Remove one attempt — so a student can take a one-attempt quiz again. */
    public function destroySubmission(Request $request, int $quizId, int $submissionId): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($quizId);
        $quiz->submissions()->findOrFail($submissionId)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Re-queue AI grading after a failure (no charge was made). */
    public function retryAiGrading(Request $request, int $quizId, int $submissionId): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($quizId);
        $submission = $quiz->submissions()->findOrFail($submissionId);

        abort_unless($submission->ai_grade_status === QuizSubmission::AI_FAILED, 422, 'Nothing to retry.');

        $submission->update(['ai_grade_status' => QuizSubmission::AI_QUEUED]);
        GradeOpenAnswersJob::dispatch($submission->id);

        return response()->json(['ai_grade_status' => QuizSubmission::AI_QUEUED]);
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
        return $sub->totals();
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($id);
        $data = $request->validate([
            'is_open' => ['sometimes', 'boolean'],
            'opens_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600'],
            'password_required' => ['sometimes', 'boolean'],
            'show_results' => ['sometimes', 'boolean'],
            'ai_grading' => ['sometimes', 'boolean'],
            'shuffle_options' => ['sometimes', 'boolean'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'one_attempt' => ['sometimes', 'boolean'],
            'fullscreen' => ['sometimes', 'boolean'],
        ]);
        // Stored as UTC instants whatever offset (or none: Baku) was sent.
        foreach (['opens_at', 'expires_at'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = LocalTime::parse($data[$key]);
            }
        }
        $quiz->update($data);

        return response()->json($quiz->load('classroom:id,name'));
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
