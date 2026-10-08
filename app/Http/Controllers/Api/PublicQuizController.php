<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GradeOpenAnswersJob;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Support\Credits;
use App\Support\QuestionGrading;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Student-facing assignment runner at /quiz/{id}. Two audiences:
 *
 *  LINK share (classroom_id null): anyone with the link; password when
 *  password_required (the legacy flow — all pre-existing rows). Multiple
 *  attempts allowed, anonymous or logged-in.
 *
 *  CLASS share: logged-in student members only (via linked roster entries),
 *  no password unless the teacher opted in, ONE attempt with resume.
 */
class PublicQuizController extends Controller
{
    /** Status + flags so the runner can render the right entry state. */
    public function info(int $id): JsonResponse
    {
        $quiz = Quiz::findOrFail($id);

        return response()->json([
            'title' => $quiz->title,
            'kind' => $quiz->kind,
            'open' => $quiz->isLive(),
            'expired' => $quiz->isExpired(),
            'opens_at' => $quiz->opens_at?->toIso8601String(),
            'not_yet_open' => $quiz->isNotYetOpen(),
            'expires_at' => $quiz->expires_at?->toIso8601String(),
            'duration_minutes' => $quiz->duration_minutes,
            'password_required' => $quiz->password_required,
            'requires_login' => $quiz->isClassShare(),
            'show_results' => $quiz->show_results,
        ]);
    }

    /** Gate entry (see matrix above), assign a variant, return its questions. */
    public function start(Request $request, int $id): JsonResponse
    {
        $quiz = Quiz::findOrFail($id);
        $viewer = auth('sanctum')->user();

        $data = $request->validate([
            'name' => [$viewer ? 'nullable' : 'required', 'string', 'max:120'],
            'password' => [$quiz->password_required ? 'required' : 'nullable', 'string', 'max:50'],
        ]);

        // Gate order: closed → expired → not yet open → audience.
        abort_unless($quiz->is_open, 403, trans('quiz.closed'));
        abort_if($quiz->isExpired(), 403, trans('quiz.expired'));
        abort_if($quiz->isNotYetOpen(), 403, trans('quiz.not_yet_open'));

        if ($quiz->isClassShare()) {
            abort_if($viewer === null, 401, trans('quiz.login_required'));
            abort_unless($viewer->role === User::ROLE_STUDENT, 403, trans('quiz.students_only'));
            abort_unless(
                $quiz->classroom !== null && $quiz->classroom->hasStudentUser($viewer),
                403,
                trans('quiz.not_class_member'),
            );
        }

        if ($quiz->password_required) {
            abort_unless(
                strtoupper(trim((string) ($data['password'] ?? ''))) === strtoupper((string) $quiz->code),
                403,
                trans('quiz.wrong_password'),
            );
        }

        // Class assignments: one attempt per student, with resume.
        if ($quiz->isClassShare() && $viewer) {
            $existing = QuizSubmission::where('quiz_id', $quiz->id)
                ->where('user_id', $viewer->id)
                ->latest()
                ->first();

            if ($existing !== null && $existing->submitted_at !== null) {
                $existing->load('questionSet.questions');

                return response()->json([
                    'message' => trans('quiz.already_submitted'),
                    'submitted' => true,
                    ...($quiz->show_results ? $existing->totals() : []),
                ], 409);
            }

            if ($existing !== null) {
                // Resume the started attempt: same token, same variant.
                $set = QuestionSet::with('questions')->find($existing->question_set_id);
                if ($set !== null) {
                    return response()->json([
                        'token' => $existing->token,
                        'title' => $quiz->title,
                        'resumed' => true,
                        'deadline_at' => $this->deadlineFor($quiz, $existing)?->toIso8601String(),
                        'questions' => $this->questionPayload($set),
                    ]);
                }
            }
        }

        $set = QuestionSet::where('group_id', $quiz->group_id)
            ->where('status', 'completed')
            ->with('questions')
            ->inRandomOrder()
            ->first();

        abort_if($set === null, 409, 'This quiz is not ready yet.');

        $submission = QuizSubmission::create([
            'quiz_id' => $quiz->id,
            // Attribute to the viewer's account when a token is sent along;
            // the anonymous link flow stays exactly as before (null).
            'user_id' => $viewer?->id,
            'question_set_id' => $set->id,
            'token' => (string) Str::uuid(),
            'student_name' => trim((string) ($data['name'] ?? '')) ?: $viewer?->name ?? 'Student',
            'max_score' => QuestionGrading::autoMax($set->questions),
        ]);

        return response()->json([
            'token' => $submission->token,
            'title' => $quiz->title,
            'deadline_at' => $this->deadlineFor($quiz, $submission)?->toIso8601String(),
            'questions' => $this->questionPayload($set),
        ]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'answers' => ['nullable', 'array'],
        ]);

        $quiz = Quiz::findOrFail($id);
        $submission = QuizSubmission::where('quiz_id', $quiz->id)
            ->where('token', $data['token'])
            ->firstOrFail();

        abort_if($submission->submitted_at !== null, 409, trans('quiz.already_submitted'));

        // Timed attempt: reject past the deadline, with a small grace window
        // for network latency (the client auto-submits when the timer ends).
        $deadline = $this->deadlineFor($quiz, $submission);
        abort_if($deadline !== null && Carbon::now()->gt($deadline->copy()->addSeconds(30)), 403, trans('quiz.time_up'));

        $set = QuestionSet::with('questions')->findOrFail($submission->question_set_id);
        $answers = $data['answers'] ?? [];

        // Deterministic auto-grading for every objective type; open questions
        // stay with the teacher / AI grader.
        $score = 0.0;
        $max = 0;
        foreach ($set->questions as $q) {
            if (! QuestionGrading::isAutoGraded($q)) {
                continue;
            }
            $max += $q->points;
            $score += QuestionGrading::score($q, $answers[$q->id] ?? null);
        }
        $score = round($score, 2);

        $submission->update([
            'answers' => $answers,
            'score' => $score,
            'max_score' => $max,
            'submitted_at' => Carbon::now(),
        ]);

        // AI autograding of open answers: opt-in per assignment, silently
        // skipped when the teacher can't afford it (manual grading remains).
        $hasOpenAnswers = $set->questions->contains(fn ($q) => $q->type === 'open'
            && is_string($answers[$q->id] ?? null) && trim($answers[$q->id]) !== '');
        $gradingCost = Credits::cost((int) config('credits.grading_cost_per_submission', 1), $quiz->user);

        if ($quiz->ai_grading && $hasOpenAnswers && ($quiz->user?->credits ?? 0) >= $gradingCost) {
            $submission->update(['ai_grade_status' => QuizSubmission::AI_QUEUED]);
            GradeOpenAnswersJob::dispatch($submission->id);
        }

        if (! $quiz->show_results) {
            return response()->json(['submitted' => true]);
        }

        return response()->json(['score' => $score, 'max_score' => $max]);
    }

    /**
     * When the attempt must be handed in: started-at + duration, further
     * clamped by the assignment's hard expiry. Null = untimed.
     */
    private function deadlineFor(Quiz $quiz, QuizSubmission $submission): ?Carbon
    {
        $byDuration = $quiz->duration_minutes !== null
            ? $submission->created_at->copy()->addMinutes($quiz->duration_minutes)
            : null;

        if ($byDuration === null) {
            return $quiz->expires_at;
        }

        return $quiz->expires_at !== null && $quiz->expires_at->lt($byDuration)
            ? $quiz->expires_at
            : $byDuration;
    }

    /**
     * The student payload never includes answers/explanations. Matching right
     * columns and ordering items are sent in the question's deterministic
     * shuffled order — the grader recomputes the same shuffle, so display
     * positions in the student's answers translate back to canonical indexes.
     */
    private function questionPayload(QuestionSet $set)
    {
        return $set->questions->map(function ($q) {
            $base = [
                'id' => $q->id,
                'type' => $q->type,
                'prompt' => $q->prompt,
                'passage' => $q->passage,
                'figure' => $q->figure,
                // Aligned with the choices; the answer-key figure never goes to students.
                'option_figures' => in_array($q->type, [Question::TYPE_MCQ, Question::TYPE_TRUE_FALSE], true) ? $q->option_figures : null,
                'options' => $q->options ?? [],
                'left' => [],
                'points' => $q->points,
            ];

            if ($q->type === Question::TYPE_MATCHING) {
                $pairs = $q->options ?? [];
                $shuffle = $q->shuffledIndexes(count($pairs));
                $base['left'] = array_map(fn ($p) => $p['l'] ?? '', $pairs);
                $base['options'] = array_map(fn ($i) => $pairs[$i]['r'] ?? '', $shuffle);
            } elseif ($q->type === Question::TYPE_ORDERING) {
                $items = $q->options ?? [];
                $shuffle = $q->shuffledIndexes(count($items));
                $base['options'] = array_map(fn ($i) => $items[$i] ?? '', $shuffle);
            }

            return $base;
        })->values();
    }
}
