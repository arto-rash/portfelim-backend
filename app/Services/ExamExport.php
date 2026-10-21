<?php

namespace App\Services;

use App\Support\VennMath;
use App\Models\QuestionSet;
use App\Support\CodeLanguage;
use App\Support\CodeMarkup;
use App\Support\ExamLabels;
use App\Support\ExamMarkup;
use App\Support\FigureImages;
use App\Support\MusicMath;
use App\Support\MathImages;
use App\Support\Passages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Paragraph;
use Throwable;

/** Builds the test / answer-key documents as raw bytes (so they can be downloaded or zipped). */
class ExamExport
{
    /** @var array<int, string> */
    private array $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    public function pdf(QuestionSet $set, bool $answers): string
    {
        $set->loadMissing('questions');
        $this->prefetchMath([$set]);
        $view = $answers ? 'pdf.answers' : 'pdf.test';
        $data = $answers ? ['set' => $set] : ['set' => $set, 'withAnswers' => false];

        // Every image is embedded as a data URI (formulas, brand mark), so the
        // PDF never needs the network — and must not wait on it.
        return Pdf::loadHTML(CodeMarkup::forPdf(view($view, $data)->render()))->setOption('isRemoteEnabled', false)
            // Only the glyphs the document uses: the three full DejaVu fonts were two thirds of every file.
            ->setOption('isFontSubsettingEnabled', true)
            ->output();
    }

    public function docx(QuestionSet $set, bool $answers): string
    {
        $set->loadMissing('questions');
        $this->prefetchMath([$set]);
        $phpWord = $this->buildDocx($set, $answers);

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        IOFactory::createWriter($phpWord, 'Word2007')->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /**
     * Fetch every formula the given sets will render, in one parallel batch,
     * before any document is built (see MathImages). Already-cached formulas
     * cost nothing, so calling this again per document is harmless.
     *
     * @param  iterable<QuestionSet>  $sets
     */
    public function prefetchMath(iterable $sets): void
    {
        MathImages::prefetch(self::latexIn($sets));
        // Figures too, in the same pass: both are fetched before any document is built.
        $figures = [];
        foreach ($sets as $set) {
            $set->loadMissing('questions');
            foreach ($set->questions as $q) {
                array_push($figures, ...array_filter([$q->figure, $q->answer_figure, ...($q->option_figures ?? [])]));
            }
        }
        FigureImages::prefetch($figures);
    }

    /**
     * Every formula in the sets' printable fields.
     *
     * @param  iterable<QuestionSet>  $sets
     * @return list<string>
     */
    public static function latexIn(iterable $sets): array
    {
        $latex = [];
        foreach ($sets as $set) {
            $set->loadMissing('questions');
            foreach ($set->questions as $q) {
                $fields = [$q->prompt, $q->passage, $q->answer, $q->explanation, ...array_values((array) ($q->meta['accept'] ?? []))];
                foreach ((array) ($q->options ?? []) as $opt) {
                    $fields = [...$fields, ...(is_array($opt) ? [$opt['l'] ?? '', $opt['r'] ?? ''] : [$opt])];
                }
                foreach ($fields as $field) {
                    array_push($latex, ...ExamMarkup::latexIn(is_string($field) ? $field : null));
                }
            }
        }

        return array_values(array_unique($latex));
    }

    /**
     * The other answers a fill-in takes, each rendered like the answer itself
     * (a formula as a formula, not its raw $x^2$), joined by commas.
     *
     * @param  array<int, mixed>  $accept
     */
    public static function acceptedHtml(array $accept, ?string $codeLang = null): string
    {
        $parts = array_map(
            fn ($a): string => ExamMarkup::render((string) $a, $codeLang),
            array_values(array_filter($accept, fn ($a): bool => is_string($a) && trim($a) !== '')),
        );

        return implode(', ', $parts);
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
        // Text is written to the document's XML escaped. PhpWord's default is
        // raw, so one "<" or "&" in a question (x < 5, a code block's
        // #include <iostream>) made the whole file one Word refuses to open.
        Settings::setOutputEscapingEnabled(true);

        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('DejaVu Sans');
        $phpWord->setDefaultFontSize(11);

        $section = $phpWord->addSection();

        $questions = $set->questions->values();
        $totalPoints = $questions->sum('points');
        $t = ExamLabels::for($set);

        // Ink mark, right-aligned above the title — the same one-colour build the
        // PDF uses, for the same reason: these get printed. On its own line
        // rather than floated, because Word's wrapping is not worth the risk.
        $mark = resource_path('brand/mark-ink.png');
        if (is_readable($mark)) {
            $section->addImage($mark, ['height' => 26, 'alignment' => Jc::END]);
        }

        // Told apart on paper at a glance: the variant on its own line, top right.
        $variants = $set->group_id ? QuestionSet::where('group_id', $set->group_id)->count() : 1;
        if ($variants > 1) {
            $section->addText($t['variant'].' '.$set->variant_number, ['size' => 16, 'bold' => true], ['alignment' => Jc::END]);
        }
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

        // Always render in the teacher's chosen order with continuous numbering.
        $this->addMixedQuestions($section, $questions, $withAnswers, $t);

        return $phpWord;
    }

    /**
     * Position-order rendering for sets with the newer question types
     * (true/false, fill-in, matching, ordering, passages).
     *
     * @param  array<string, string>  $t
     */
    private function addMixedQuestions(Section $section, $questions, bool $withAnswers, array $t): void
    {
        $passageRuns = Passages::runs($questions);
        // The language each question's inline code is coloured in, as on screen.
        $codeLangs = CodeLanguage::forQuestions($questions);

        foreach ($questions as $i => $q) {
            $lang = $codeLangs[$i] ?? null;
            if (! $withAnswers && isset($passageRuns[$i])) {
                $title = ExamLabels::passageRange($t, $i + 1, $passageRuns[$i] + 1).' '.$t['passage_title'];
                $section->addTextBreak();
                $this->addHtml($section, '<p><strong>'.e($title).'</strong></p><p>'.ExamMarkup::render($q->passage, $lang).'</p>');
            }

            $html = $this->promptHtml($i, $q, $withAnswers, $t, $lang);
            $pad = '<p>&nbsp;&nbsp;&nbsp;';

            switch ($q->type) {
                case 'mcq':
                case 'true_false':
                    $options = $q->options ?? [];
                    $correctIndex = array_search($q->answer, $options, true);
                    if (! empty($q->option_figures)) {
                        // Choices that are figures two to a row, as on the PDF, not one under another down two pages.
                        $html .= $this->optionFiguresTable($q, $options, $lang);
                    } else {
                        foreach ($options as $oi => $opt) {
                            $line = ($this->letters[$oi] ?? ($oi + 1)).'. '.ExamMarkup::render($opt, $lang);
                            if ($withAnswers && $oi === $correctIndex) {
                                $line = '<strong>'.$line.'</strong>';
                            }
                            $html .= $pad.$line.'</p>';
                        }
                    }
                    // Spell the answer out as well as bolding it. PhpWord's HTML
                    // parser drops <strong> inside these list paragraphs, which
                    // left the Word answer key with the correct option marked in
                    // no way at all — for the two commonest question types. The
                    // explicit line also matches the PDF key and survives a
                    // photocopy, which bold does not.
                    if ($withAnswers) {
                        $letter = $correctIndex !== false
                            ? ($this->letters[$correctIndex] ?? ($correctIndex + 1)).'. '
                            : '';
                        $html .= '<p><strong>'.$t['answer'].':</strong> '.$letter.ExamMarkup::render($q->answer, $lang).'</p>';
                    }
                    break;

                case 'fill_blank':
                    if (! empty($q->meta['music_input'])) {
                        // Notes as the answer: written on the figure on the test; named and drawn in the key.
                        if ($withAnswers) {
                            $html .= '<p><strong>'.$t['answer'].':</strong> '.e(MusicMath::answerLabel($q->meta['music_input'], $q->answer, ($q->figure['names'] ?? null) === 'letters' ? 'letters' : 'solfege', $q->figure['lang'] ?? 'az')).'</p>';
                            if (($keyFigure = MusicMath::withAnswer($q->figure, $q->meta['music_input'], $q->answer)) && ($img = FigureImages::html($keyFigure, 300)) !== '') {
                                $html .= '<p>'.$img.'</p>';
                            }
                        }
                        break;
                    }
                    if ($withAnswers) {
                        $html .= '<p><strong>'.$t['answer'].':</strong> '.ExamMarkup::render($q->answer, $lang).'</p>';
                        if (! empty($q->meta['accept'])) {
                            $html .= '<p><em>'.$t['accepted'].': '.self::acceptedHtml($q->meta['accept'], $lang).'</em></p>';
                        }
                    } elseif (! str_contains($q->prompt, '____')) {
                        $html .= '<p>'.str_repeat('_', 40).'</p>';
                    }
                    break;

                case 'matching':
                    $pairs = $q->options ?? [];
                    $shuffle = $q->shuffledIndexes(count($pairs));
                    if ($withAnswers) {
                        $displayOf = array_flip($shuffle);
                        $key = [];
                        foreach ($pairs as $pi => $pair) {
                            $key[] = ($pi + 1).'–'.($this->letters[$displayOf[$pi] ?? $pi] ?? '?');
                        }
                        $html .= '<p><strong>'.$t['answer'].':</strong> '.implode(', ', $key).'</p>';
                        foreach ($pairs as $pair) {
                            $html .= $pad.ExamMarkup::render($pair['l'] ?? '', $lang).' → '.ExamMarkup::render($pair['r'] ?? '', $lang).'</p>';
                        }
                    } else {
                        $html .= '<p><em>'.$t['match_hint'].'</em></p>';
                        foreach ($pairs as $pi => $pair) {
                            $left = ($pi + 1).'. '.ExamMarkup::render($pair['l'] ?? '', $lang).' [&nbsp;&nbsp;&nbsp;]';
                            $right = ($this->letters[$pi] ?? ($pi + 1)).'. '.ExamMarkup::render($pairs[$shuffle[$pi]]['r'] ?? '', $lang);
                            $html .= $pad.$left.'&nbsp;&nbsp;&nbsp;&nbsp;'.$right.'</p>';
                        }
                    }
                    break;

                case 'ordering':
                    $items = $q->options ?? [];
                    if ($withAnswers) {
                        $ordered = [];
                        $shown = array_flip($q->shuffledIndexes(count($items)));
                        foreach ($items as $oi => $item) {
                            $ordered[] = ($oi + 1).'. ('.($this->letters[$shown[$oi]] ?? '?').') '.ExamMarkup::render($item, $lang);
                        }
                        $html .= '<p><strong>'.$t['answer'].':</strong> '.implode(' → ', $ordered).'</p>';
                    } else {
                        $shuffle = $q->shuffledIndexes(count($items));
                        $html .= '<p><em>'.$t['order_hint'].'</em></p>';
                        foreach ($shuffle as $di => $ci) {
                            $html .= $pad.'[&nbsp;&nbsp;&nbsp;] '.($this->letters[$di] ?? ($di + 1)).'. '.ExamMarkup::render($items[$ci] ?? '', $lang).'</p>';
                        }
                    }
                    break;

                default: // open
                    if ($withAnswers && ! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn') {
                        // The model answer written into the diagram's parts, and in words.
                        if (($keyFigure = VennMath::withAnswer($q->figure, $q->meta['venn_key'] ?? [])) && ($img = FigureImages::html($keyFigure, 460)) !== '') {
                            $html .= '<p>'.$img.'</p>';
                        }
                        $html .= '<p><strong>'.$t['model_answer'].':</strong> '.nl2br(e((string) $q->answer)).'</p>';
                        break;
                    }
                    if ($withAnswers) {
                        $html .= '<p><strong>'.$t['model_answer'].':</strong> '.ExamMarkup::render($q->answer, $lang).'</p>';
                    }
            }

            if ($withAnswers && $q->answer_figure && ($answerFigure = FigureImages::html($q->answer_figure, 300)) !== '') {
                $html .= '<p>'.$answerFigure.'</p>';
            }
            if ($withAnswers && $q->explanation) {
                $html .= '<p><em>'.ExamMarkup::render($q->explanation, $lang).'</em></p>';
            }
            if ($withAnswers) {
                $metaLine = ExamLabels::metaLine($q->meta, $t);
                if ($metaLine !== '') {
                    $html .= '<p><em>'.e($metaLine).'</em></p>';
                }
            }

            $this->addHtml($section, $html);

            // Lines to write on, except under a Venn diagram (its parts are written in).
            if (! $withAnswers && $q->type === 'open' && ! (! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn')) {
                for ($l = 0; $l < 3; $l++) {
                    $section->addText(str_repeat('_', 70), ['color' => '999999']);
                }
            }
        }
    }

    /**
     * Figure choices in a borderless table, two to a row: each its letter
     * (and caption, unless only "II") above its figure.
     *
     * @param  array<int, mixed>  $options
     */
    private function optionFiguresTable(mixed $q, array $options, ?string $lang): string
    {
        $rows = '';
        foreach (array_chunk($options, 2, true) as $row) {
            $cells = '';
            foreach ($row as $oi => $opt) {
                $figure = $q->option_figures[$oi] ?? null;
                $caption = $figure && preg_match('/^\s*[IVX]+\s*$/', (string) $opt) ? '' : ' '.ExamMarkup::render((string) $opt, $lang);
                $image = $figure ? FigureImages::html($figure, 260) : '';
                $cells .= '<td>'.($this->letters[$oi] ?? ($oi + 1)).'.'.$caption.($image !== '' ? '<br />'.$image : '').'</td>';
            }
            $rows .= '<tr>'.$cells.'</tr>';
        }

        // In a paragraph, as a prompt's own table is: addHtml() lifts it out of one.
        return '<p><table>'.$rows.'</table></p>';
    }

    /** @param  array<string, string>  $t */
    private function promptHtml(int $index, mixed $q, bool $withAnswers, array $t, ?string $lang): string
    {
        $points = $withAnswers ? '' : ' ('.$q->points.' '.$t['points_short'].')';

        $figure = $q->figure ? FigureImages::html($q->figure) : '';

        // Space above each question: Word's paragraphs have none, and the questions ran into each other.
        return '<p style="margin-top: 10pt;"><strong>'.($index + 1).'. </strong>'.ExamMarkup::render($q->prompt, $lang).$points.'</p>'
            .($figure !== '' ? '<p>'.$figure.'</p>' : '');
    }

    /** Every outermost table and list closed out of its paragraph, nested ones and all. */
    private static function liftBlocks(string $html): string
    {
        $offset = 0;
        while (preg_match('#<(table|ul|ol)\b#i', $html, $open, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$tag, $start] = [strtolower($open[1][0]), $open[0][1]];
            $depth = 0;
            $end = $start;
            while (preg_match('#<(/?)'.$tag.'\b[^>]*>#i', $html, $mark, PREG_OFFSET_CAPTURE, $end) === 1) {
                $depth += $mark[1][0] === '/' ? -1 : 1;
                $end = $mark[0][1] + strlen($mark[0][0]);
                if ($depth === 0) {
                    break;
                }
            }
            if ($depth !== 0) {
                break;
            }
            $html = substr($html, 0, $start).'</p>'.substr($html, $start, $end - $start).'<p>'.substr($html, $end);
            $offset = $end + 7;
        }

        return $html;
    }

    private function addHtml(Section $section, string $html): void
    {
        $from = $section->countElements();
        // Word holds no table or list inside a paragraph: a prompt's table of values, or the
        // editor's bulleted list, stands between two (a list inside one made PhpWord throw,
        // and the question fell back to plain text).
        $html = self::liftBlocks($html);
        $html = preg_replace('#<p>\s*</p>#', '', $html) ?? $html;
        try {
            Html::addHtml($section, CodeMarkup::forWord($html), false, false);
        } catch (Throwable $e) {
            // Plain text keeps the question on paper; the log says what Word's reader could not take.
            report($e);
            $section->addText(trim(html_entity_decode(strip_tags($html))));
        }

        // One question's paragraphs kept on one page, as the PDF keeps them: Word otherwise left
        // a question's text at the foot of a page and its figure or its choices on the next.
        $added = array_slice($section->getElements(), $from);
        foreach ($added as $element) {
            // A row (a figure choice's letter and figure, a table's line) never split across pages.
            if ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    $row->getStyle()->setCantSplit(true);
                }
            }
        }
        array_pop($added);
        foreach ($added as $element) {
            $style = method_exists($element, 'getParagraphStyle') ? $element->getParagraphStyle() : null;
            if ($style instanceof Paragraph) {
                $style->setKeepNext(true);
            }
        }
    }
}
