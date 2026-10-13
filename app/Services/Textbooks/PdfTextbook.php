<?php

namespace App\Services\Textbooks;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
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

        return ['page_count' => $n, 'pages' => $pages] + self::structure($toc, $texts, $n);
    }

    /**
     * A scanned book (no text layer): once OCR has filled the pages, find
     * the printed contents page among them and split the book by it.
     * Null when no contents page is found (the 4-page slices stay).
     *
     * @param  array<int, string>  $texts  page texts after OCR, in order
     * @return array{topics: array<int, string>, sections: array}|null
     */
    public static function structureFromOcr(array $texts): ?array
    {
        $n = count($texts);
        $candidates = array_unique(array_merge(range(0, min(14, $n - 1)), range(max(0, $n - 12), $n - 1)));
        foreach ($candidates as $i) {
            if (! preg_match(self::TOC_HEADING, mb_substr((string) $texts[$i], 0, 300))) {
                continue;
            }
            $toc = [];
            for ($k = $i; $k < min($n, $i + 4); $k++) {
                $entries = self::parseOcrTocText((string) $texts[$k], $n);
                if (count($entries) < 2) {
                    break;
                }
                $toc = array_merge($toc, $entries);
            }
            if (count($toc) >= 3) {
                $s = self::structure($toc, $texts, $n);

                return $s['topics'] !== [] ? $s : null;
            }
        }

        return null;
    }

    /**
     * Contents entries → topics + section ranges, shifted by the printed-vs-PDF
     * page offset; 4-page slices when there is no contents page.
     *
     * @param  array<int, array{title: string, page: int}>  $toc
     * @param  array<int, string>  $texts
     * @return array{topics: array<int, string>, sections: array}
     */
    private static function structure(array $toc, array $texts, int $n): array
    {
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
            $entries = [];
        }

        return [
            'topics' => array_values(array_unique(array_map(fn ($e) => $e['title'], $entries))),
            'sections' => $sections,
        ];
    }

    /**
     * One page as a JPEG (for Tesseract / the AI), or null when it won't
     * render. A few pages (huge vector art) take pdftoppm minutes at full
     * resolution: those get one try at a lower one, then are skipped, so one
     * page never fails the whole book.
     */
    public function renderPage(string $path, int $page): ?string
    {
        foreach ([[(int) config('curriculum.pdf_dpi', 250), 120], [150, 300]] as [$dpi, $timeout]) {
            $prefix = tempnam(sys_get_temp_dir(), 'pg');
            try {
                $r = Process::timeout($timeout)->run([
                    $this->tool('pdftoppm'), '-jpeg', '-r', (string) $dpi,
                    '-f', (string) $page, '-l', (string) $page, '-singlefile', $path, $prefix,
                ]);
                $file = $prefix.'.jpg';

                return $r->successful() && is_file($file) ? (string) file_get_contents($file) : null;
            } catch (ProcessTimedOutException) {
                continue;
            } finally {
                @unlink($prefix);
                @unlink($prefix.'.jpg');
            }
        }

        return null;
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
     * Entries of a contents page read by OCR. Dot leaders come back as junk
     * ("ИНФОРМАЦИЯ В ТЕХНИКЕ ‚ а же вт Бао наз 6"), so a title ends where the
     * leader starts; lines that are mostly junk, and page numbers that run
     * backwards (misread digits), are dropped.
     *
     * @return array<int, array{title: string, page: int}>
     */
    public static function parseOcrTocText(string $text, int $maxPage = 999): array
    {
        $out = [];
        $last = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line === '' || preg_match(self::TOC_HEADING, $line) && mb_strlen($line) < 30
                || ! preg_match('/^(.*\p{L}.*?)\s*(\d{1,3})\s*\W?$/u', $line, $m)) {
                continue;
            }
            $page = (int) $m[2];
            // The leader: a run of dots/commas, a lone mark between spaces, or ". junk".
            $title = preg_split('/\s*(?:[.…·_,‚„:;`\'"‘’-]\s*){2,}|\s[.,‚„`·:;]\s|\.\s+(?=\p{Ll})/u', $m[1])[0];
            $title = (string) preg_replace('/^[^\p{L}\d]*(?:\p{L}{1,2}[^\p{L}\s]+\s+)?/u', '', $title);
            $title = (string) preg_replace('/(?:\s+\p{Ll}{1,2})+$/u', '', $title);
            $title = trim($title, " \t.,;:-—‚„`'\"");
            // An upper-case title ("ЛОГИЧЕСКИЕ СУЖДЕНИЯ еее"): lower-case words at its ends are leader junk.
            if (preg_match_all('/\b\p{Lu}{4,}\b/u', $title) >= 1 && preg_match_all('/\p{Lu}/u', $title) > preg_match_all('/\p{Ll}/u', $title)) {
                $title = trim((string) preg_replace(['/(?:[\s,;:]+\p{Ll}+)+$/u', '/^(?:\p{Ll}+\s+)+/u'], '', $title), ' ,;:');
            }
            $title = (string) preg_replace('/^(\d{1,2})[,;]\s/u', '$1. ', $title);

            $words = array_values(array_filter(explode(' ', $title), fn ($w) => preg_match('/\p{L}/u', $w)));
            $real = array_filter($words, fn ($w) => mb_strlen((string) preg_replace('/\P{L}/u', '', $w)) >= 3);
            $long = array_filter($words, fn ($w) => mb_strlen((string) preg_replace('/\P{L}/u', '', $w)) >= 4);
            if ($words === [] || $long === [] || count($real) / count($words) < 0.6 || $page < $last || $page > $maxPage) {
                continue;
            }
            $out[] = ['title' => $title, 'page' => $page];
            $last = $page;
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
