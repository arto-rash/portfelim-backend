<?php

namespace App\Services\Textbooks;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A textbook PDF (trims.edu.az) → pages + table of contents, with poppler:
 *   pdfinfo    – page count
 *   pdftotext  – the text layer (reading order; -raw for the contents page)
 *   pdftoppm   – a page image for OCR when the page has no text layer
 * The PDFs carry no outline, so the topics come from the printed
 * "Mündəricat" / "Содержание" page, shifted by the printed-vs-PDF page offset.
 */
class PdfTextbook
{
    private const TOC_HEADING = '/m[üu]nd[əe]ricat|содержание|оглавление|\bcontents\b/iu';

    public function tool(string $name): string
    {
        return (string) config("curriculum.ocr_tools.{$name}", $name);
    }

    /** Whether poppler's tools are installed. */
    public function available(): bool
    {
        return Process::timeout(20)->run([$this->tool('pdfinfo'), '-v'])->successful();
    }

    public function pageCount(string $path): int
    {
        $r = Process::timeout(60)->run([$this->tool('pdfinfo'), $path]);
        if (! $r->successful() || ! preg_match('/^Pages:\s+(\d+)/m', $r->output(), $m)) {
            throw new RuntimeException('pdfinfo could not read the PDF');
        }

        return (int) $m[1];
    }

    /**
     * @return array{page_count: int, topics: array<int, string>, pages: array<int, array{href: string, text: string, image: ?string}>, sections: array}
     */
    public function extract(string $path): array
    {
        $n = $this->pageCount($path);
        $raw = $this->text($path, 1, $n);
        $texts = array_slice(array_pad(explode("\f", $raw), $n, ''), 0, $n);

        // Contents page(s): near the front or the back of the book, read in
        // -raw order (two-column contents pages stay one entry per line).
        $tocRaw = [];
        $candidates = array_unique(array_merge(range(0, min(14, $n - 1)), range(max(0, $n - 12), $n - 1)));
        foreach ($candidates as $i) {
            if (! preg_match(self::TOC_HEADING, mb_substr(PdfTextCleaner::basic($texts[$i]), 0, 300))) {
                continue;
            }
            for ($k = $i; $k < min($n, $i + 4); $k++) {
                $raw = $this->text($path, $k + 1, $k + 1, true);
                if (count(self::parseTocText(PdfTextCleaner::basic($raw))) < 2) {
                    break;
                }
                $tocRaw[] = $raw;
            }
            if ($tocRaw !== []) {
                break;
            }
        }

        // Clean the pages and the contents together (one vocabulary repairs both).
        $clean = PdfTextCleaner::cleanBook(array_merge($texts, $tocRaw));
        $texts = array_slice($clean, 0, $n);
        $toc = [];
        foreach (array_slice($clean, $n) as $t) {
            $toc = array_merge($toc, self::parseTocText($t));
        }

        $pages = [];
        foreach ($texts as $i => $t) {
            $t = trim($t);
            $scanned = mb_strlen((string) preg_replace('/\s+/u', '', $t)) < 25;
            $pages[] = ['href' => 'page-'.($i + 1), 'text' => $scanned ? '' : $t, 'image' => $scanned ? (string) ($i + 1) : null];
        }

        $offset = self::pageOffset($texts);
        $entries = [];
        foreach ($toc as $e) {
            $entries[] = ['title' => $e['title'], 'start' => $e['page'] + $offset - 1];
        }
        usort($entries, fn ($a, $b) => $a['start'] <=> $b['start']);
        $sections = BookStructure::sections($entries, $n);

        // No contents page: fall back to 4-page slices so the text is still usable.
        if ($sections === []) {
            for ($s = 0; $s < $n; $s += 4) {
                $sections[] = ['section' => null, 'title' => 'Səhifə '.($s + 1).'–'.min($n, $s + 4), 'start' => $s, 'end' => min($n, $s + 4)];
            }
        }

        return [
            'page_count' => $n,
            'topics' => array_values(array_unique(array_map(fn ($e) => $e['title'], $entries))),
            'pages' => $pages,
            'sections' => $sections,
        ];
    }

    /** One page as a JPEG (for Tesseract / the AI). */
    public function renderPage(string $path, int $page): ?string
    {
        $prefix = tempnam(sys_get_temp_dir(), 'pg');
        try {
            $r = Process::timeout(120)->run([
                $this->tool('pdftoppm'), '-jpeg', '-r', (string) config('curriculum.pdf_dpi', 250),
                '-f', (string) $page, '-l', (string) $page, '-singlefile', $path, $prefix,
            ]);
            $file = $prefix.'.jpg';

            return $r->successful() && is_file($file) ? (string) file_get_contents($file) : null;
        } finally {
            @unlink($prefix);
            @unlink($prefix.'.jpg');
        }
    }

    private function text(string $path, int $first, int $last, bool $raw = false): string
    {
        $args = [$this->tool('pdftotext'), '-enc', 'UTF-8', '-f', (string) $first, '-l', (string) $last];
        if ($raw) {
            $args[] = '-raw';
        }
        $r = Process::timeout(300)->run([...$args, $path, '-']);
        if (! $r->successful()) {
            throw new RuntimeException('pdftotext failed: '.trim($r->errorOutput()));
        }

        return $r->output();
    }

    /**
     * Entries of a printed contents page: "Title ........ 12", titles may wrap
     * onto the next line. Unit headings ("1. Funksiyalar", no page number)
     * and their wrapped lines are dropped – topics are the numbered pages.
     *
     * @return array<int, array{title: string, page: int}>
     */
    public static function parseTocText(string $text): array
    {
        $out = [];
        $pending = '';
        $inHeading = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line === '' || preg_match(self::TOC_HEADING, $line) && mb_strlen($line) < 30) {
                continue;
            }
            if (preg_match('/^(.*?\S)\s*(?:[.…·_]\s*){2,}\s*(\d{1,3})$/u', $line, $m)
                || preg_match('/^(.*\p{L}.*?)\s{1,}(\d{1,3})$/u', $line, $m) && ! preg_match('/^\d{1,2}\.\s/u', $line)) {
                $title = trim((string) preg_replace('/[\s.…·_]+$/u', '', trim(($inHeading ? '' : $pending).' '.$m[1])));
                if (preg_match('/\p{L}{2,}/u', $title)) {
                    $out[] = ['title' => $title, 'page' => (int) $m[2]];
                }
                $pending = '';
                $inHeading = false;

                continue;
            }
            if (preg_match('/^(?:\d{1,2}\.|[IVX]+\.|BÖLMƏ|FƏSİL|РАЗДЕЛ|ГЛАВА|UNIT)\s*\S/u', $line)) {
                $inHeading = true; // a unit heading (no page number) – not a topic
                $pending = '';

                continue;
            }
            $pending = mb_strlen($pending) > 150 ? $line : trim($pending.' '.$line);
        }

        return $out;
    }

    /**
     * PDF page index − printed page number, from the page numbers printed at
     * the top or bottom of the pages (the most common difference wins).
     *
     * @param  array<int, string>  $texts
     */
    public static function pageOffset(array $texts): int
    {
        $votes = [];
        foreach ($texts as $i => $t) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $t) ?: []), fn ($l) => $l !== ''));
            if ($lines === []) {
                continue;
            }
            $edge = array_unique(array_merge(array_slice($lines, 0, 2), array_slice($lines, -2)));
            foreach ($edge as $l) {
                if (preg_match('/^(\d{1,3})(?:\s|$)/u', $l, $m) || preg_match('/\s(\d{1,3})$/u', $l, $m)) {
                    $d = ($i + 1) - (int) $m[1];
                    if ($d >= -2 && $d <= 40) {
                        $votes[$d] = ($votes[$d] ?? 0) + 1;
                    }
                }
            }
        }
        if ($votes === []) {
            return 0;
        }
        arsort($votes);

        return reset($votes) >= 3 ? (int) array_key_first($votes) : 0;
    }
}
