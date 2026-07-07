<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Services\RosterLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Students joining a class by its join code (routes under role:student,
 * except the public preview). Joining finds-or-creates the teacher's roster
 * entry for this student and links it — idempotent by construction.
 */
class ClassInviteController extends Controller
{
    /** Public preview: class + teacher name for the join form. */
    public function show(string $code): JsonResponse
    {
        $classroom = Classroom::where('join_code', strtoupper($code))
            ->with('teacher:id,name')
            ->firstOrFail();

        return response()->json([
            'name' => $classroom->name,
            'subject' => $classroom->subject,
            'teacher' => $classroom->teacher->name,
        ]);
    }

    public function join(Request $request, string $code): JsonResponse
    {
        $classroom = Classroom::where('join_code', strtoupper($code))->firstOrFail();
        $student = $request->user();
        $teacher = $classroom->teacher;

        // Resolve the roster identity for this (teacher, student) pair:
        // already-linked entry → email match (link it) → create a linked one.
        $entry = $teacher->rosterStudents()->where('linked_user_id', $student->id)->first();

        if (! $entry) {
            $entry = $teacher->rosterStudents()
                ->whereRaw('lower(email) = ?', [mb_strtolower($student->email)])
                ->first();
            if ($entry) {
                RosterLinker::linkRosterEntry($entry);
            }
        }

        if (! $entry) {
            $entry = $teacher->rosterStudents()->create([
                'name' => $student->name,
                'email' => $student->email,
                'linked_user_id' => $student->id,
            ]);
        }

        $classroom->students()->syncWithoutDetaching([$entry->id]);

        return response()->json([
            'classroom' => [
                'id' => $classroom->id,
                'name' => $classroom->name,
                'teacher' => $teacher->name,
            ],
            'message' => trans('classes.joined'),
        ]);
    }

    /** The student's classes across every teacher. */
    public function myClasses(Request $request): JsonResponse
    {
        $classes = Classroom::query()
            ->whereHas('students', fn ($q) => $q->where('linked_user_id', $request->user()->id))
            ->with('teacher:id,name')
            ->withCount('students')
            ->latest()
            ->get()
            ->map(fn (Classroom $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'subject' => $c->subject,
                'teacher' => $c->teacher->name,
                'students_count' => $c->students_count,
            ]);

        return response()->json($classes);
    }
}
