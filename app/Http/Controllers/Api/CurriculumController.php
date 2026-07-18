<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CurriculumGrounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurriculumController extends Controller
{
    /**
     * Does an official textbook exist for this (curriculum, subject, grade)?
     * Powers the "using official curriculum" chip on the new-exam form.
     */
    public function lookup(Request $request, CurriculumGrounding $grounding): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'integer', 'min:1', 'max:12'],
            'curriculum' => ['nullable', 'string', 'max:100'],
        ]);

        $curriculum = $data['curriculum'] ?? config('curriculum.source');
        $grade = (int) ($data['grade'] ?? 0);

        if ($grade < 1 || empty($data['subject'])) {
            return response()->json(['available' => false]);
        }

        return response()->json($grounding->lookup($curriculum, $data['subject'], $grade));
    }
}
