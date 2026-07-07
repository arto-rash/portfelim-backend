<?php

namespace App\Services;

use App\Models\Material;
use App\Support\ExamMarkup;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Html;
use Throwable;

/** Builds material documents (lesson plan / worksheet / notes) as raw bytes. */
class MaterialExport
{
    public function pdf(Material $material): string
    {
        return Pdf::loadView('pdf.material', [
            'material' => $material,
            'html' => ExamMarkup::markdownToHtml((string) $material->content, mathAsImages: true),
        ])->setOption('isRemoteEnabled', true)->output();
    }

    public function docx(Material $material): string
    {
        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('DejaVu Sans');
        $phpWord->setDefaultFontSize(11);

        $section = $phpWord->addSection();
        $section->addText($material->title, ['size' => 18, 'bold' => true]);
        $section->addTextBreak();

        $html = ExamMarkup::markdownToHtml((string) $material->content, mathAsImages: true);

        try {
            Html::addHtml($section, $html, false, false);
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
