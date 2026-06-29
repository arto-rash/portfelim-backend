<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ExamExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DocxController extends Controller
{
    public function __construct(private ExamExport $export) {}

    public function test(Request $request, int $id): Response
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        return $this->respond($this->export->docx($set, false), $this->export->filename($set, false, 'docx'));
    }

    public function answers(Request $request, int $id): Response
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        return $this->respond($this->export->docx($set, true), $this->export->filename($set, true, 'docx'));
    }

    private function respond(string $bytes, string $filename): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
