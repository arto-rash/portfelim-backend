<?php

namespace App\Services;

use App\Models\Material;
use App\Support\CodeMarkup;
use App\Support\ExamMarkup;
use App\Support\MathImages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use Throwable;

/** Builds material documents (lesson plan / worksheet / notes) as raw bytes. */
class MaterialExport
{
    public function pdf(Material $material): string
    {
        MathImages::prefetch(ExamMarkup::latexInMarkdown($material->content));

        // Formulas are embedded as data URIs (MathImages); nothing to fetch.
        return Pdf::loadHTML(CodeMarkup::forPdf(view('pdf.material', [
            'material' => $material,
            'html' => ExamMarkup::markdownToHtml((string) $material->content, mathAsImages: true),
        ])->render()))->setOption('isRemoteEnabled', false)
            // Only the glyphs the document uses: the three full DejaVu fonts were two thirds of every file.
            ->setOption('isFontSubsettingEnabled', true)
            ->output();
    }

    public function docx(Material $material): string
    {
        // Escaped text, or one "<" or "&" makes a file Word cannot open (see ExamExport).
        Settings::setOutputEscapingEnabled(true);

        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('DejaVu Sans');
        $phpWord->setDefaultFontSize(11);

        $section = $phpWord->addSection();
        $section->addText($material->title, ['size' => 18, 'bold' => true]);
        $section->addTextBreak();

        MathImages::prefetch(ExamMarkup::latexInMarkdown($material->content));
        $html = ExamMarkup::markdownToHtml((string) $material->content, mathAsImages: true);

        try {
            Html::addHtml($section, CodeMarkup::forWord($html), false, false);
        } catch (Throwable) {
            $section->addText(trim(html_entity_decode(strip_tags($html))));
        }

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        IOFactory::createWriter($phpWord, 'Word2007')->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    public function filename(Material $material, string $ext): string
    {
        return (Str::slug($material->title) ?: 'material').'.'.$ext;
    }
}
