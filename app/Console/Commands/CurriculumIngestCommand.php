<?php

namespace App\Console\Commands;

use App\Models\CurriculumBook;
use App\Services\EpubExtractor;
use App\Services\Textbooks\PdfTextbook;
use App\Services\Textbooks\ReaderSource;
use App\Services\Textbooks\ScannedPageOcr;
use App\Services\Textbooks\TextbookClassifier;
use App\Services\Textbooks\TrimsCatalog;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Imports official textbooks into the grounding corpus (curriculum_books +
 * curriculum_chapters). Sources:
 *   epub   – e-derslik.edu.az EPUB download (/books/N/N.epub)
 *   reader – e-derslik's online reader (player/index3.php?book_id=N), for the
 *            books with no EPUB; every page is an XHTML file with real text
 *   auto   – epub, falling back to reader (default)
 *   trims  – trims.edu.az PDFs (newest editions); stored as source_id "trims:N"
 * Scanned pages: Tesseract (free) and, in hybrid mode, the AI only for pages
 * Tesseract reads badly or formula-heavy pages (config curriculum.ocr).
 * Gentle + resumable: sequential, sleeps between requests, skips stored books
 * (unless --force), downloads go to the temp dir and are deleted.
 *
 *   php artisan curriculum:ingest --subjects=math,physics --grades=5-11
 *   php artisan curriculum:ingest --book=905 --dry-run
 *   php artisan curriculum:ingest --source=trims --subjects=math --grades=10
 */
class CurriculumIngestCommand extends Command
{
    protected $signature = 'curriculum:ingest
        {--source=auto : auto|epub|reader (e-derslik.edu.az) or trims (trims.edu.az PDFs)}
        {--subjects= : Comma-separated canonical keys, or "all" (default: config core_subjects)}
        {--grades= : Grade or range, e.g. 8 or 5-11 (default: 1-11)}
        {--book= : One book: e-derslik id, or trims resource id with --source=trims}
        {--force : Re-ingest even if already stored}
        {--limit=0 : Stop after N books (0 = no limit)}
        {--no-ocr : Leave scanned (image-only) pages empty}
        {--ocr= : tesseract|ai|hybrid (default: config curriculum.ocr)}
        {--ocr-batch=6 : Pages per AI OCR request}
        {--dry-run : Only report per book: source, pages, text/scanned pages, estimated AI pages and $; no AI calls, no DB writes}
        {--sample=6 : Dry run: scanned pages per book read with Tesseract to estimate the AI share}';

    protected $description = 'Ingest official curriculum textbooks (e-derslik EPUB/reader, trims.edu.az PDF) into the grounding corpus';

    private string $base;

    private array $report = [];

    public function handle(EpubExtractor $epub, ScannedPageOcr $ocr, PdfTextbook $pdf): int
    {
        // Page images + AI payloads: give this one-time CLI job real headroom.
        @ini_set('memory_limit', '1536M');

        $this->base = rtrim((string) config('curriculum.base_url'), '/');
        $source = (string) $this->option('source');
        if (! in_array($source, ['auto', 'epub', 'reader', 'trims'], true)) {
            $this->error('--source must be auto, epub, reader or trims.');

            return self::FAILURE;
        }
        $mode = (string) ($this->option('ocr') ?: config('curriculum.ocr', 'hybrid'));
        if (! in_array($mode, ScannedPageOcr::MODES, true)) {
            $this->error('--ocr must be tesseract, ai or hybrid.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        if (! $this->option('no-ocr') && $mode !== 'ai' && $ocr->tesseract()->languages() === []) {
            $hint = 'Install it: brew install tesseract tesseract-lang (Mac) / apt install tesseract-ocr tesseract-ocr-aze tesseract-ocr-rus (Ubuntu), or set TESSERACT_PATH.';
            if (! $dry) {
                $this->error("Tesseract is not available for --ocr={$mode}. {$hint}");

                return self::FAILURE;
            }
            $this->warn("Tesseract not found – the estimate assumes every scanned page goes to the AI. {$hint}");
        }
        if ($source === 'trims' && ! $pdf->available()) {
            $this->error('trims PDFs need poppler (pdfinfo, pdftotext, pdftoppm): brew install poppler / apt install poppler-utils.');

            return self::FAILURE;
        }

        $subjects = $this->subjects();
        [$gMin, $gMax] = $this->gradeRange((string) $this->option('grades'));
        $force = (bool) $this->option('force');
        $limit = (int) $this->option('limit');

        $candidates = $source === 'trims' ? $this->trimsCandidates() : $this->ederslikCandidates();
        $this->info(count($candidates).' catalog book(s); filtering to ['.implode(',', $subjects)."] grades {$gMin}-{$gMax}"
            .($dry ? ' (dry run: no AI, no DB writes)' : ''));

        $done = 0;
        $stored = 0;
        $chapters = 0;
        $cost = 0.0;

        foreach ($candidates as $c) {
            if ($limit > 0 && $done >= $limit) {
                break;
            }
            $cls = TextbookClassifier::classify($c['title']);
            $key = $cls['subject_key'];
            if ($cls['skip'] !== null || ! in_array($key, $subjects, true)) {
                if ($this->option('book')) {
                    $this->warn("  book {$c['id']} \"{$c['title']}\": ".($cls['skip'] ?? "subject {$key} not selected"));
                }

                continue;
            }
            if ($cls['grade'] !== null && ($cls['grade'] < $gMin || $cls['grade'] > $gMax)) {
                continue;
            }
            $sourceId = $source === 'trims' ? 'trims:'.$c['id'] : (string) $c['id'];
            $exists = CurriculumBook::where('source_id', $sourceId)->exists();
            if ($exists && ! $force && ! $dry) {
                continue; // resumable
            }

            $this->line("→ {$sourceId}: {$key} grade ".($cls['grade'] ?? '?')." – {$c['title']}");

            try {
                $row = $this->ingestBook($c, $sourceId, $source, $cls, $mode, $epub, $ocr, $pdf);
                $row['stored'] = $exists ? 'yes' : '';
                $this->report[] = $row;
                $done++;
                $cost += $row['ai_cost'];
                if (! $dry && $row['chapters'] !== null) {
                    $stored++;
                    $chapters += $row['chapters'];
                }
            } catch (Throwable $e) {
                $this->warn("  ! failed {$sourceId}: ".$e->getMessage());
            }

            usleep((int) config('curriculum.request_delay_ms', 700) * 1000);
        }

        if ($dry) {
            $this->table(
                ['id', 'source', 'subject', 'gr', 'title', 'pages', 'text', 'scanned', 'AI pages (est)', 'AI $ (est)', 'topics', 'sections', 'stored'],
                array_map(fn ($r) => [
                    $r['id'], $r['source'], $r['subject'], $r['grade'], mb_strimwidth($r['title'], 0, 44, '…'),
                    $r['pages'], $r['text_pages'], $r['scanned'], $r['ai_pages'], number_format($r['ai_cost'], 2),
                    $r['topics'], $r['sections'], $r['stored'],
                ], $this->report),
            );
            $this->info(sprintf('Dry run: %d book(s), est. %d AI page(s), est. $%.2f. Nothing written.',
                count($this->report), array_sum(array_column($this->report, 'ai_pages')), $cost));

            return self::SUCCESS;
        }

        $this->info(sprintf('Done. Stored/updated %d book(s), %d chapter(s). AI OCR cost $%.4f.', $stored, $chapters, $cost));

        return self::SUCCESS;
    }

    /**
     * @param  array{id: string, title: string}  $c
     * @param  array{subject_key: ?string, grade: ?int, lang: string}  $cls
     */
    private function ingestBook(array $c, string $sourceId, string $source, array $cls, string $mode, EpubExtractor $epub, ScannedPageOcr $ocr, PdfTextbook $pdf): array
    {
        $tmp = null;
        try {
            [$book, $used, $tmp, $image] = $this->load($c, $source, $epub, $pdf);

            $pages = $book['pages'];
            $scanned = array_values(array_filter(array_keys($pages), fn ($i) => $pages[$i]['text'] === '' && $pages[$i]['image'] !== null));
            $textPages = count(array_filter($pages, fn ($p) => $p['text'] !== ''));
            $stats = ['scanned' => count($scanned), 'ai' => 0, 'ai_cost' => 0.0, 'tesseract' => 0];

            if ($scanned !== [] && ! $this->option('no-ocr')) {
                $opts = [
                    'mode' => $mode,
                    'subject' => $cls['subject_key'],
                    'tess_lang' => TextbookClassifier::tesseractLang($cls['subject_key'], $cls['lang']),
                    'ai_lang' => TextbookClassifier::aiLanguage($cls['subject_key'], $cls['lang']),
                    'batch' => (int) $this->option('ocr-batch'),
                    'dry_run' => (bool) $this->option('dry-run'),
                    'sample' => $ocr->tesseract()->languages() === [] ? 0 : (int) $this->option('sample'),
                ];
                if (! $opts['dry_run']) {
                    $this->line("  OCR ({$mode}, tesseract {$opts['tess_lang']}): ".count($scanned).' scanned page(s)');
                }
                $res = $ocr->run($pages, $scanned, $image, $opts, fn ($m) => $this->warn($m));
                $pages = $res['pages'];
                $stats = $res['stats'];
            }

            // A scanned PDF: its contents page is readable only now, after OCR.
            if ($used === 'trims' && ($book['topics'] ?? []) === [] && $stats['scanned'] > 0 && ! $this->option('dry-run')) {
                $found = PdfTextbook::structureFromOcr(array_map(fn ($p) => (string) $p['text'], $pages));
                if ($found !== null) {
                    $book = array_merge($book, $found);
                    $this->line('  contents page read from the scan: '.count($found['topics']).' topic(s)');
                }
            }

            $chapters = $epub->assembleChapters($pages, $book['sections']);
            $row = [
                'id' => $sourceId, 'source' => $used, 'subject' => $cls['subject_key'], 'grade' => $cls['grade'] ?? $book['grade'] ?? '?',
                'title' => $c['title'], 'pages' => count($pages), 'text_pages' => $textPages, 'scanned' => $stats['scanned'],
                'ai_pages' => $stats['ai'], 'ai_cost' => (float) $stats['ai_cost'], 'topics' => count($book['topics'] ?? []),
                'sections' => count($book['sections']), 'chapters' => null,
            ];

            if ($this->option('dry-run')) {
                return $row;
            }

            $this->line(sprintf('  %d page(s): %d text, %d scanned (%d Tesseract, %d AI, $%.4f) → %d topic(s), %d chapter(s)',
                count($pages), $textPages, $stats['scanned'], $stats['tesseract'], $stats['ai'], $stats['ai_cost'], $row['topics'], count($chapters)));

            // Nothing usable – don't store an "available but empty" book.
            if (($book['topics'] ?? []) === [] && $chapters === []) {
                $this->warn("  ! skipped {$sourceId}: no topics or lesson text extracted"
                    .($this->option('no-ocr') ? ' (--no-ocr; scanned book needs OCR)' : ''));

                return $row;
            }

            $row['chapters'] = $this->store($sourceId, $c, $cls, $book, $chapters);

            return $row;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Fetch the book from its source.
     *
     * @return array{0: array, 1: string, 2: ?string, 3: callable(string): ?string} [book, source used, temp file, image loader]
     */
    private function load(array $c, string $source, EpubExtractor $epub, PdfTextbook $pdf): array
    {
        if ($source === 'trims') {
            $url = rtrim((string) config('curriculum.trims_url'), '/')."/site/resource.php?id={$c['id']}";
            $meta = TrimsCatalog::parseResource((string) $this->get($url), $url);
            if ($meta['pdf'] === null) {
                throw new RuntimeException('no PDF link on the resource page');
            }
            $tmp = $this->download($meta['pdf'], 'pdf');
            $book = $pdf->extract($tmp) + ['title' => $meta['title'], 'authors' => $meta['authors'], 'publisher' => null, 'isbn' => null, 'description' => null, 'grade' => null];

            return [$book, 'trims', $tmp, fn (string $ref) => $pdf->renderPage($tmp, (int) $ref)];
        }

        if ($source !== 'reader') {
            $tmp = null;
            try {
                $tmp = $this->download("{$this->base}/books/{$c['id']}/{$c['id']}.epub", 'epub');
                $book = $epub->parse($tmp);

                return [$book, 'epub', $tmp, function (string $ref) use ($epub, $tmp) {
                    return $epub->entryBinaries($tmp, [$ref])[$ref] ?? null;
                }];
            } catch (Throwable $e) {
                if ($tmp !== null) {
                    @unlink($tmp);
                }
                if ($source === 'epub') {
                    throw $e;
                }
                $this->line('  no EPUB ('.$e->getMessage().') – using the online reader');
            }
        }

        $book = ReaderSource::fetch($this->base, (string) $c['id'], fn (string $u) => $this->get($u), min(150, (int) config('curriculum.request_delay_ms', 700)));
        if ($book === null) {
            throw new RuntimeException('no EPUB and no reader pages');
        }

        return [$book + ['authors' => null, 'publisher' => null, 'isbn' => null, 'description' => null, 'grade' => null], 'reader', null,
            fn (string $ref) => $this->get($ref, 60)];
    }

    private function store(string $sourceId, array $c, array $cls, array $book, array $chapters): int
    {
        return DB::transaction(function () use ($sourceId, $c, $cls, $book, $chapters) {
            $model = CurriculumBook::updateOrCreate(
                ['source_id' => $sourceId],
                [
                    'curriculum' => config('curriculum.source'),
                    'subject_key' => $cls['subject_key'],
                    'grade' => $cls['grade'] ?? $book['grade'] ?? 0,
                    // The catalog title keeps the sector and part ("(dövlət dili)", "(1-ci hissə)").
                    'title' => $c['title'] !== '' ? $c['title'] : (string) ($book['title'] ?? ''),
                    'authors' => isset($book['authors']) ? mb_substr((string) $book['authors'], 0, 250) : null,
                    'publisher' => $book['publisher'] ?? null,
                    'isbn' => $book['isbn'] ?? null,
                    'description' => $book['description'] ?? null,
                    'topics' => $book['topics'] ?? [],
                    'ingested_at' => now(),
                ],
            );

            $model->chapters()->delete();
            foreach ($chapters as $i => $ch) {
                $model->chapters()->create([
                    'section' => $ch['section'],
                    'title' => mb_substr($ch['title'], 0, 250),
                    'position' => $i + 1,
                    'text' => $ch['text'],
                ]);
            }

            return count($chapters);
        });
    }

    /** e-derslik catalog: id + title from the portal's cover list. @return array<int, array{id: string, title: string}> */
    private function ederslikCandidates(): array
    {
        $html = (string) $this->get($this->base.'/portal/index.php');
        $all = self::parsePortal($html);

        if ($book = $this->option('book')) {
            foreach ($all as $c) {
                if ($c['id'] === (string) $book) {
                    return [$c];
                }
            }

            return [['id' => (string) $book, 'title' => $this->peekTitle((string) $book)]];
        }

        return $all;
    }

    /** @return array<int, array{id: string, title: string}> */
    public static function parsePortal(string $html): array
    {
        $out = [];
        preg_match_all('/book\.php\?id=(\d+)"[^>]*>\s*<img[^>]*alt="([^"]*)"/i', $html, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $out[$x[1]] ??= ['id' => $x[1], 'title' => trim(html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
        }
        // Covers without alt text: fall back to bare ids (title read from the book page).
        preg_match_all('/book\.php\?id=(\d+)/', $html, $ids);
        foreach (array_unique($ids[1] ?? []) as $id) {
            $out[$id] ??= ['id' => $id, 'title' => ''];
        }

        return array_values($out);
    }

    /** trims catalog, or one resource with --book. @return array<int, array{id: string, title: string}> */
    private function trimsCandidates(): array
    {
        $trims = rtrim((string) config('curriculum.trims_url'), '/');
        if ($book = $this->option('book')) {
            $url = "{$trims}/site/resource.php?id={$book}";
            $meta = TrimsCatalog::parseResource((string) $this->get($url), $url);

            return [['id' => (string) $book, 'title' => (string) $meta['title']]];
        }

        return TrimsCatalog::parseListing((string) $this->get($trims.TrimsCatalog::LISTING_PATH, 60));
    }

    /** The book page title ("E-Dərslik - Fizika - 11") without the site prefix. */
    private function peekTitle(string $id): string
    {
        $html = (string) $this->get($this->base."/portal/book.php?id={$id}");
        if (! preg_match('#<title>([^<]+)#i', $html, $m)) {
            return '';
        }

        return trim((string) preg_replace('/^\s*E-D[əe]rslik\s*-\s*/ui', '', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return array<int, string> */
    private function subjects(): array
    {
        $opt = (string) $this->option('subjects');
        if ($opt === 'all') {
            return array_keys((array) config('curriculum.subject_labels'));
        }

        return $opt !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $opt))))
            : (array) config('curriculum.core_subjects');
    }

    /** @return array{0:int,1:int} */
    private function gradeRange(string $opt): array
    {
        if ($opt === '') {
            return [1, 11];
        }
        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $opt, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        return [(int) $opt, (int) $opt];
    }

    /** Download to a temp file (deleted by the caller). */
    private function download(string $url, string $ext): string
    {
        $body = $this->get($url, 180);
        if ($body === null || strlen($body) < 1000) {
            throw new RuntimeException("download failed: {$url}");
        }
        $stem = (string) tempnam(sys_get_temp_dir(), 'edu');
        @unlink($stem);
        $tmp = $stem.'.'.$ext;
        file_put_contents($tmp, $body);

        return $tmp;
    }

    private function get(string $url, int $timeout = 30): ?string
    {
        try {
            $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Jabish curriculum ingest)'])
                ->timeout($timeout)
                ->retry(2, 1500, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->get($url);
        } catch (ConnectionException) {
            return null;
        }

        return $res->successful() ? $res->body() : null;
    }
}
