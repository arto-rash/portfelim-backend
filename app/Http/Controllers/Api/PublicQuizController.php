<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Student-facing quiz at /quiz/{id}. The id identifies the quiz; a separate
 * password (quiz.code) gates entry. Students have no account.
 */
class PublicQuizController extends Controller
{
    /** Title + status so the student page can render before the password. */
    public function info(int $id): JsonResponse
    {
        $quiz = Quiz::findOrFail($id);

        return response()->json([
            'title' => $quiz->title,
            'open' => $quiz->isLive(),
            'expired' => $quiz->isExpired(),
        ]);
    }

    /** Verify the password, assign a random (completed) variant, return its questions. */
    public function start(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:50'],
        ]);

        $quiz = Quiz::findOrFail($id);
        abort_if($quiz->isExpired(), 403, 'This quiz link has expired.');
        abort_unless($quiz->is_open, 403, 'This quiz is closed.');
        abort_unless(strtoupper(trim($data['password'])) === strtoupper((string) $quiz->code), 403, 'Wrong password.');

        $set = QuestionSet::where('group_id', $quiz->group_id)
            ->where('status', 'completed')
            ->with('questions')
            ->inRandomOrder()
            ->first();

        abort_if($set === null, 409, 'This quiz is not ready yet.');

        $submission = QuizSubmission::create([
            'quiz_id' => $quiz->id,
            // Attribute to the viewer's account when a token is sent along;
            // the anonymous flow stays exactly as before (null).
            'user_id' => auth('sanctum')->user()?->id,
            'question_set_id' => $set->id,
            'token' => (string) Str::uuid(),
            'student_name' => $data['name'],
            'max_score' => $set->questions->where('type', 'mcq')->sum('points'),
        ]);

        $questions = $set->questions->map(fn ($q) => [
            'id' => $q->id,
            'type' => $q->type,
            'prompt' => $q->prompt,
            'options' => $q->options ?? [],
            'points' => $q->points,
        ])->values();

        return response()->json([
            'token' => $submission->token,
            'title' => $quiz->title,
            'questions' => $questions,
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

        abort_if($submission->submitted_at !== null, 409, 'This quiz was already submitted.');

        $set = QuestionSet::with('questions')->findOrFail($submission->question_set_id);
        $answers = $data['answers'] ?? [];

        $score = 0;
        $max = 0;
        foreach ($set->questions as $q) {
            if ($q->type !== 'mcq') {
                continue;
            }
            $options = $q->options ?? [];
            $correctIndex = array_search($q->answer, $options, true);
            $max += $q->points;
            $chosen = $answers[$q->id] ?? null;
            if ($chosen !== null && (int) $chosen === $correctIndex) {
                $score += $q->points;
            }
        }

        $submission->update([
            'answers' => $answers,
            'score' => $score,
            'max_score' => $max,
            'submitted_at' => Carbon::now(),
        ]);

        return response()->json(['score' => $score, 'max_score' => $max]);
    }
}
