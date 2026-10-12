<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lesson;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A teacher's calendar lessons (routes under role:teacher). Weekly series are
 * expanded virtually by Lesson::occurrencesBetween.
 */
class LessonController extends Controller
{
    /** Max window (~2 month views) so open-ended series stay bounded. */
    private const MAX_WINDOW_DAYS = 62;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
        ]);

        $from = LocalTime::parse($data['from']);
        $to = LocalTime::parse($data['to']);

        if ($from->diffInDays($to) > self::MAX_WINDOW_DAYS) {
            throw ValidationException::withMessages([
                'to' => ['Window too large (max '.self::MAX_WINDOW_DAYS.' days).'],
            ]);
        }

        return response()->json(Lesson::occurrencesBetween($request->user(), $from, $to));
    }

    public function store(Request $request): JsonResponse
    {
        $lesson = $request->user()->lessons()->create($this->validated($request));

        return response()->json($lesson->load('student:id,name'), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $lesson = $request->user()->lessons()->findOrFail($id);
        $lesson->update($this->validated($request));

        return response()->json($lesson->load('student:id,name'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->lessons()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'roster_student_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'recurs_weekly' => ['sometimes', 'boolean'],
            'recurrence_until' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        // The student must belong to this teacher.
        $request->user()->rosterStudents()->findOrFail($data['roster_student_id']);

        if (empty($data['recurs_weekly'])) {
            $data['recurrence_until'] = null;
        }

        // UTC instants whatever offset (or none: Baku) was sent.
        $data['starts_at'] = LocalTime::parse($data['starts_at']);
        $data['ends_at'] = LocalTime::parse($data['ends_at']);

        return $data;
    }
}
