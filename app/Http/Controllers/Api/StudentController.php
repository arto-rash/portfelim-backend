<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lesson;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\RosterStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Student dashboard data (routes under role:student).
 */
class StudentController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $student = $request->user();

        // Upcoming lessons across every teacher whose roster links this
        // account, expanded for the next 14 days.
        $from = Carbon::now();
        $to = Carbon::now()->addDays(14);

        $lessons = [];
        $rosterEntries = RosterStudent::query()
            ->where('linked_user_id', $student->id)
            ->with('teacher:id,name')
            ->get();

        foreach ($rosterEntries->groupBy('user_id') as $entries) {
            $teacher = $entries->first()->teacher;
            $entryIds = $entries->pluck('id')->all();

            foreach (Lesson::occurrencesBetween($teacher, $from, $to) as $occ) {
                if (in_array($occ['student']['id'], $entryIds, true)) {
                    $lessons[] = [
                        'title' => $occ['title'],
                        'teacher' => $teacher->name,
                        'starts_at' => $occ['starts_at'],
                        'ends_at' => $occ['ends_at'],
                        'recurs_weekly' => $occ['recurs_weekly'],
                    ];
                }
            }
        }

        usort($lessons, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));

        // Quiz history: submissions made while logged in.
        $submissions = QuizSubmission::query()
            ->where('user_id', $student->id)
            ->whereNotNull('submitted_at')
            ->with('quiz:id,title')
            ->latest('submitted_at')
            ->limit(50)
            ->get()
            ->map(fn (QuizSubmission $s) => [
                'id' => $s->id,
                'quiz_title' => $s->quiz?->title,
                'score' => $s->score,
                'max_score' => $s->max_score,
                'submitted_at' => $s->submitted_at->toIso8601String(),
            ]);

        return response()->json([
            'lessons' => $lessons,
            'submissions' => $submissions,
        ]);
    }

    /**
     * Everything assigned to the student's classes — homework and exams —
     * with a per-student status and (when results are visible) their score.
     */
    public function assignments(Request $request): JsonResponse
    {
        $student = $request->user();

        $classroomIds = \App\Models\Classroom::query()
            ->whereHas('students', fn ($q) => $q->where('linked_user_id', $student->id))
            ->pluck('id');

        $quizzes = Quiz::query()
            ->whereIn('classroom_id', $classroomIds)
            ->with(['classroom:id,name', 'user:id,name'])
            ->latest()
            ->get();

        $submissions = QuizSubmission::query()
            ->where('user_id', $student->id)
            ->whereIn('quiz_id', $quizzes->pluck('id'))
            ->with('questionSet.questions')
            ->get()
            ->keyBy('quiz_id');

        $payload = $quizzes->map(function (Quiz $quiz) use ($submissions) {
            $sub = $submissions->get($quiz->id);
            $submitted = $sub?->submitted_at !== null;

            $status = match (true) {
                $submitted && $quiz->show_results && $sub->isFullyGraded() => 'graded',
                $submitted => 'submitted',
                $quiz->isNotYetOpen() => 'upcoming',
                $quiz->isLive() => 'open',
                default => 'closed',
            };

            return [
                'id' => $quiz->id,
                'title' => $quiz->title,
                'kind' => $quiz->kind,
                'classroom' => $quiz->classroom?->name,
                'teacher' => $quiz->user?->name,
                'status' => $status,
                'started' => $sub !== null && ! $submitted,
                'opens_at' => $quiz->opens_at?->toIso8601String(),
                'expires_at' => $quiz->expires_at?->toIso8601String(),
                'show_results' => $quiz->show_results,
                // No detail link when the teacher hides results.
                'submission_id' => $submitted && $quiz->show_results ? $sub->id : null,
                'submitted_at' => $submitted ? $sub->submitted_at->toIso8601String() : null,
                ...($submitted && $quiz->show_results ? $sub->totals() : []),
            ];
        });

        return response()->json($payload);
    }

    /**
     * The student's own graded submission, question by question. Available
     * once submitted and only while the teacher keeps results visible.
     */
    public function submission(Request $request, int $id): JsonResponse
    {
        $submission = QuizSubmission::query()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('submitted_at')
            ->with(['quiz:id,title,kind,show_results,user_id', 'questionSet.questions'])
            ->findOrFail($id);

        abort_unless($submission->quiz?->show_results ?? false, 403, trans('quiz.results_hidden'));

        $answers = $submission->answers ?? [];
        $effective = $submission->effectiveGrades();
        $aiFeedback = $submission->ai_feedback ?? [];

        $questions = $submission->questionSet->questions->map(function ($q) use ($answers, $effective, $aiFeedback) {
            $options = $q->options ?? [];
            $correctIndex = array_search($q->answer, $options, true);
            $studentVal = $answers[$q->id] ?? null;
            $isOpen = $q->type === 'open';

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
                'student_text' => $isOpen && is_string($studentVal) ? $studentVal : null,
                'is_correct' => $q->type === 'mcq' ? ($studentVal !== null && (int) $studentVal === $correctIndex) : null,
                // The grade that counts (teacher override or AI suggestion).
                'awarded' => $isOpen && array_key_exists($q->id, $effective) ? $effective[$q->id] : null,
                'feedback' => $isOpen ? ($aiFeedback[$q->id] ?? null) : null,
            ];
        })->values();

        return response()->json([
            'id' => $submission->id,
            'quiz_title' => $submission->quiz?->title,
            'kind' => $submission->quiz?->kind,
            'score' => $submission->score,
            'max_score' => $submission->max_score,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'questions' => $questions,
            ...$submission->totals(),
        ]);
    }

    /** Class materials shared by the student's teachers, newest first. */
    public function materials(Request $request): JsonResponse
    {
        $classroomIds = $this->studentClassroomIds($request->user()->id);

        $materials = \App\Models\Material::query()
            ->where('status', \App\Models\Material::STATUS_COMPLETED)
            ->whereHas('classrooms', fn ($q) => $q->whereIn('classrooms.id', $classroomIds))
            ->with(['user:id,name', 'classrooms:id,name'])
            ->latest()
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'title' => $m->title,
                'kind' => $m->kind,
                'language' => $m->language,
                'teacher' => $m->user?->name,
                'classrooms' => $m->classrooms
                    ->whereIn('id', $classroomIds)
                    ->pluck('name')
                    ->values(),
                'created_at' => $m->created_at->toIso8601String(),
            ]);

        return response()->json($materials);
    }

    /** Read one class material — gated by membership in a class it's shared to. */
    public function material(Request $request, int $id): JsonResponse
    {
        $classroomIds = $this->studentClassroomIds($request->user()->id);

        $material = \App\Models\Material::query()
            ->where('status', \App\Models\Material::STATUS_COMPLETED)
            ->whereHas('classrooms', fn ($q) => $q->whereIn('classrooms.id', $classroomIds))
            ->with('user:id,name')
            ->findOrFail($id);

        return response()->json([
            'id' => $material->id,
            'title' => $material->title,
            'kind' => $material->kind,
            'language' => $material->language,
            'teacher' => $material->user?->name,
            'content_html' => \App\Support\ExamMarkup::markdownToHtml((string) $material->content),
            'created_at' => $material->created_at->toIso8601String(),
        ]);
    }

    /** Ids of the classes this student account belongs to (via linked roster). */
    private function studentClassroomIds(int $userId)
    {
        return \App\Models\Classroom::query()
            ->whereHas('students', fn ($q) => $q->where('linked_user_id', $userId))
            ->pluck('id');
    }

    /**
     * The linked student's lessons as calendar occurrences for [from, to].
     * Shaped exactly like the teacher /lessons feed, but the "student" slot
     * carries the TEACHER — the student calendar is coloured/labelled by teacher.
     */
    public function lessons(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
        ]);

        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);

        if ($from->diffInDays($to) > 62) {
            throw ValidationException::withMessages([
                'to' => ['Window too large (max 62 days).'],
            ]);
        }

        $student = $request->user();
        $occurrences = [];

        $rosterEntries = RosterStudent::query()
            ->where('linked_user_id', $student->id)
            ->with('teacher:id,name')
            ->get();

        foreach ($rosterEntries->groupBy('user_id') as $entries) {
            $teacher = $entries->first()->teacher;
            $entryIds = $entries->pluck('id')->all();

            foreach (Lesson::occurrencesBetween($teacher, $from, $to) as $occ) {
                if (! in_array($occ['student']['id'], $entryIds, true)) {
                    continue;
                }

                // The student calendar is coloured/labelled by teacher.
                $occ['student'] = [
                    'id' => $teacher->id,
                    'name' => $teacher->name,
                    'linked_user_id' => null,
                ];
                $occurrences[] = $occ;
            }
        }

        usort($occurrences, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));

        return response()->json($occurrences);
    }
}
