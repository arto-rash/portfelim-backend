<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PdfController extends Controller
{
    public function test(Request $request, int $id): Response
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        $pdf = Pdf::loadView('pdf.test', ['set' => $set, 'withAnswers' => false]);

        return $pdf->download($this->filename($set->title).'-test.pdf');
    }

    public function answers(Request $request, int $id): Response
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        $pdf = Pdf::loadView('pdf.answers', ['set' => $set]);

        return $pdf->download($this->filename($set->title).'-answer-key.pdf');
    }

    private function filename(string $title): string
    {
        return Str::slug($title) ?: 'exam';
    }
}
