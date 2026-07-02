<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lesson;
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
