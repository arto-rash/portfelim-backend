<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\RosterStudent;
use App\Services\RosterLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Teacher's classes (routes under role:teacher). Members are roster entries;
 * students with accounts link automatically via RosterLinker / join codes.
 */
class ClassroomController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $classes = $request->user()->classrooms()
            ->withCount('students')
            ->latest()
            ->get();

        return response()->json($classes);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
        ]);

        $classroom = $request->user()->classrooms()->create([
            ...$data,
            'join_code' => Classroom::generateJoinCode(),
        ]);
        $classroom->loadCount('students');

        return response()->json($classroom, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);

        return response()->json([
            ...$classroom->toArray(),
            'students' => $classroom->students()
                ->orderBy('name')
                ->get()
                ->map(fn (RosterStudent $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'email' => $s->email,
                    'linked' => $s->linked_user_id !== null,
                ]),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
        ]);

        $classroom->update($data);

        return response()->json($classroom->loadCount('students'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);

        // Close class-shared assignments first: classroom_id nulls on delete,
        // which would otherwise silently turn a passwordless class share into
        // an open public link.
        $request->user()->quizzes()
            ->where('classroom_id', $classroom->id)
            ->update(['is_open' => false]);

        $classroom->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Add a member: an existing roster entry OR a new {name, email?}. */
    public function addStudent(Request $request, int $id): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);

        $data = $request->validate([
            'roster_student_id' => ['nullable', 'integer'],
            'name' => ['required_without:roster_student_id', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc,filter', 'max:255'],
        ]);

        if (! empty($data['roster_student_id'])) {
            $student = $request->user()->rosterStudents()->findOrFail($data['roster_student_id']);
        } elseif (! empty($data['email'])) {
            // Email is the roster identity (unique per teacher) — match on it
            // alone so a name variation doesn't violate unique(user_id, email).
            $student = $request->user()->rosterStudents()->firstOrCreate(
                ['email' => $data['email']],
                ['name' => $data['name']],
            );
            RosterLinker::linkRosterEntry($student);
        } else {
            $student = $request->user()->rosterStudents()->firstOrCreate(
                ['name' => $data['name'], 'email' => null],
            );
        }

        $classroom->students()->syncWithoutDetaching([$student->id]);

        return response()->json([
            'id' => $student->id,
            'name' => $student->name,
            'email' => $student->email,
            'linked' => $student->fresh()->linked_user_id !== null,
        ], 201);
    }

    public function removeStudent(Request $request, int $id, int $rosterStudentId): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);
        $classroom->students()->detach($rosterStudentId);

        return response()->json(['message' => 'Removed.']);
    }

    public function regenerateCode(Request $request, int $id): JsonResponse
    {
        $classroom = $request->user()->classrooms()->findOrFail($id);
        $classroom->update(['join_code' => Classroom::generateJoinCode()]);

        return response()->json(['join_code' => $classroom->join_code]);
    }
}
