<?php

namespace App\Services;

use App\Models\QuestionSet;
use App\Support\ExamLabels;
use App\Support\ExamMarkup;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Html;
use Throwable;

/** Builds the test / answer-key documents as raw bytes (so they can be downloaded or zipped). */
class ExamExport
{
    /** @var array<int, string> */
    private array $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    public function pdf(QuestionSet $set, bool $answers): string
    {
        $set->loadMissing('questions');
        $view = $answers ? 'pdf.answers' : 'pdf.test';
        $data = $answers ? ['set' => $set] : ['set' => $set, 'withAnswers' => false];

        return Pdf::loadView($view, $data)->setOption('isRemoteEnabled', true)->output();
    }

    public function docx(QuestionSet $set, bool $answers): string
    {
        $set->loadMissing('questions');
        $phpWord = $this->buildDocx($set, $answers);

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        IOFactory::createWriter($phpWord, 'Word2007')->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    public function filename(QuestionSet $set, bool $answers, string $ext): string
    {
        $base = Str::slug($set->title) ?: 'exam';
        if ($set->group_id && $set->variant_number) {
            $base .= '-variant-'.$set->variant_number;
        }

        return $base.($answers ? '-answer-key' : '-test').'.'.$ext;
    }

    private function buildDocx(QuestionSet $set, bool $withAnswers): PhpWord
    {
        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('DejaVu Sans');
        $phpWord->setDefaultFontSize(11);

        $section = $phpWord->addSection();

        $mcq = $set->questions->where('type', 'mcq')->values();
        $open = $set->questions->where('type', 'open')->values();
        $totalPoints = $set->questions->sum('points');
        $t = ExamLabels::for($set);

        $section->addText($set->title, ['size' => 18, 'bold' => true]);
        $section->addText(
            $withAnswers ? $t['answer_key'] : $t['total_points'].': '.$totalPoints,
            ['size' => 10, 'color' => '555555'],
        );

        if (! $withAnswers) {
            $section->addTextBreak();
            $section->addText(
                $t['name'].': ____________________      '.$t['date'].': ____________      '
                    .$t['score'].': ______ / '.$totalPoints,
                ['size' => 10],
            );
        }

        if ($mcq->isNotEmpty()) {
            $section->addTextBreak();
            $section->addText($t['part_mcq'], ['size' => 13, 'bold' => true]);

            foreach ($mcq as $i => $q) {
                $html = $this->promptHtml($i, $q, $withAnswers, $t);
                $options = $q->options ?? [];
                $correctIndex = array_search($q->answer, $options, true);

                foreach ($options as $oi => $opt) {
                    $line = ($this->letters[$oi] ?? ($oi + 1)).'. '.ExamMarkup::render($opt);
                    if ($withAnswers && $oi === $correctIndex) {
                        $line = '<strong>'.$line.'</strong>';
                    }
                    $html .= '<p>&nbsp;&nbsp;&nbsp;'.$line.'</p>';
                }

                if ($withAnswers && $q->explanation) {
                    $html .= '<p><em>'.ExamMarkup::render($q->explanation).'</em></p>';
                }

                $this->addHtml($section, $html);
            }
        }

        if ($open->isNotEmpty()) {
            $section->addTextBreak();
            $section->addText($t['part_open'], ['size' => 13, 'bold' => true]);

            foreach ($open as $i => $q) {
                $html = $this->promptHtml($i, $q, $withAnswers, $t);

                if ($withAnswers) {
                    $html .= '<p><strong>'.$t['model_answer'].':</strong> '.ExamMarkup::render($q->answer).'</p>';
                    if ($q->explanation) {
                        $html .= '<p><em>'.ExamMarkup::render($q->explanation).'</em></p>';
                    }
                }

                $this->addHtml($section, $html);

                if (! $withAnswers) {
                    for ($l = 0; $l < 3; $l++) {
                        $section->addText(str_repeat('_', 70), ['color' => '999999']);
                    }
                }
            }
        }

        return $phpWord;
    }

    /** @param  array<string, string>  $t */
    private function promptHtml(int $index, mixed $q, bool $withAnswers, array $t): string
    {
        $points = $withAnswers ? '' : ' ('.$q->points.' '.$t['points_short'].')';

        return '<p><strong>'.($index + 1).'. </strong>'.ExamMarkup::render($q->prompt).$points.'</p>';
    }

    private function addHtml(Section $section, string $html): void
    {
        try {
            Html::addHtml($section, $html, false, false);
        } catch (Throwable $e) {
            $section->addText(trim(html_entity_decode(strip_tags($html))));
        }
    }
}
