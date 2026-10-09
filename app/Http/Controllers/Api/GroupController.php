<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ExamExport;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

class GroupController extends Controller
{
    public function __construct(private ExamExport $export) {}

    /**
     * Zip every variant's test + answer key for a group, in the chosen format —
     * or, with ?only=tests, the tests alone (what goes to the printer for a
     * class: no answer key slipped in among them).
     */
    public function download(Request $request, string $group, string $format): Response
    {
        abort_unless(in_array($format, ['pdf', 'docx'], true), 404);

        $sets = $request->user()->questionSets()
            ->where('group_id', $group)
            ->where('status', 'completed')
            ->with('questions')
            ->orderBy('variant_number')
            ->get();

        abort_if($sets->isEmpty(), 404);

        // All variants' formulas in one parallel batch, before the first document.
        $this->export->prefetchMath($sets);

        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);

        $testsOnly = $request->query('only') === 'tests';
        foreach ($sets as $set) {
            $test = $format === 'pdf' ? $this->export->pdf($set, false) : $this->export->docx($set, false);
            $zip->addFromString($this->export->filename($set, false, $format), $test);
            if (! $testsOnly) {
                $answers = $format === 'pdf' ? $this->export->pdf($set, true) : $this->export->docx($set, true);
                $zip->addFromString($this->export->filename($set, true, $format), $answers);
            }
        }

        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        $name = (Str::slug($sets->first()->title) ?: 'exam').'-variants-'.$format.'.zip';

        return response($bytes, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }
}
