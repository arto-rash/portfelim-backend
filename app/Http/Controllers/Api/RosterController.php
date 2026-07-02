<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RosterLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A teacher's private student roster (routes under role:teacher).
 */
class RosterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $students = $request->user()->rosterStudents()
            ->withCount('lessons')
            ->orderBy('name')
            ->get();

        return response()->json($students);
    }

    public function store(Request $request): JsonResponse
    {
        $student = $request->user()->rosterStudents()->create($this->validated($request));
        RosterLinker::linkRosterEntry($student);

        return response()->json($student, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $student = $request->user()->rosterStudents()->findOrFail($id);
        $student->update($this->validated($request, $id));
        RosterLinker::linkRosterEntry($student);

        return response()->json($student->loadCount('lessons'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        // Lessons cascade with the roster entry.
        $request->user()->rosterStudents()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('roster_students', 'email')
                    ->where('user_id', $request->user()->id)
                    ->ignore($ignoreId),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['email'])) {
            $data['email'] = mb_strtolower($data['email']);
        }

        return $data;
    }
}
