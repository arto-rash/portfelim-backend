<?php

namespace App\Console\Commands;

use App\Models\CurriculumBook;
use App\Services\EpubExtractor;
use App\Services\OpenRouterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Downloads official e-derslik textbooks (EPUB), extracts their curriculum
 * content, and stores it for grounding. Gentle + resumable: skips books already
 * ingested (unless --force), sleeps between requests, discards EPUB binaries.
 *
 *   php artisan curriculum:ingest --subjects=math,physics --grades=5-11
 *   php artisan curriculum:ingest --book=393        (one book by e-derslik id)
 */
class CurriculumIngestCommand extends Command
{
    protected $signature = 'curriculum:ingest
        {--subjects= : Comma-separated canonical keys (default: config core_subjects)}
        {--grades= : Grade or range, e.g. 8 or 5-11 (default: 1-11)}
        {--book= : Ingest a single e-derslik book id, skipping catalog scan}
        {--force : Re-ingest even if already stored}
        {--limit=0 : Stop after N books (0 = no limit)}
        {--no-ocr : Skip Gemini-vision OCR of scanned (image-only) pages}
        {--ocr-batch=6 : Pages per OCR request}';

    protected $description = 'Ingest official curriculum textbooks from e-derslik into the grounding corpus';

    private string $base;

    public function handle(EpubExtractor $extractor, OpenRouterService $ai): int
    {
        // OCR base64-encodes page scans — give this one-time CLI job real headroom
        // (the box has GBs free; the default 512M limit OOMs on graphics-heavy books).
        @ini_set('memory_limit', '1536M');

        $this->base = rtrim((string) config('curriculum.base_url'), '/');
        $subjects = $this->option('subjects')
            ? array_filter(array_map('trim', explode(',', (string) $this->option('subjects'))))
            : config('curriculum.core_subjects');
        [$gMin, $gMax] = $this->gradeRange((string) $this->option('grades'));
        $force = (bool) $this->option('force');
        $limit = (int) $this->option('limit');

        $ids = $this->option('book')
            ? [(string) $this->option('book')]
            : $this->catalogIds();

        $this->info(count($ids).' catalog books; filtering to ['.implode(',', $subjects)."] grades {$gMin}-{$gMax}");

        $done = 0;
        $stored = 0;
        $chapters = 0;

        foreach ($ids as $id) {
            if ($limit > 0 && $done >= $limit) {
                break;
            }

            if (! $force && CurriculumBook::where('source_id', $id)->exists()) {
                continue; // resumable
            }

            // Cheap pre-filter from the book page title before the ~16 MB download.
            [$subjectKey, $grade] = $this->peek($id);
            if ($subjectKey === null || ! in_array($subjectKey, $subjects, true)) {
                continue;
            }
            if ($grade !== null && ($grade < $gMin || $grade > $gMax)) {
                continue;
            }

            $this->line("→ book {$id}: {$subjectKey} grade ".($grade ?? '?'));

            try {
                $n = $this->ingestBook($id, $subjectKey, $extractor, $ai);
                if ($n !== null) {
                    $stored++;
                    $chapters += $n;
                    $done++;
                }
            } catch (Throwable $e) {
                $this->warn("  ! failed book {$id}: ".$e->getMessage());
            }

            usleep(700_000); // be gentle on the state portal
        }

        $this->info("Done. Stored/updated {$stored} book(s), {$chapters} chapter(s).");

        return self::SUCCESS;
    }

    /** Scrape the portal for all book ids. */
    private function catalogIds(): array
    {
        $html = (string) $this->get($this->base.'/portal/index.php');
        preg_match_all('/book\.php\?id=(\d+)/', $html, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /** Read the book page title ("E-Dərslik - Fizika - 11") -> [subjectKey, grade]. */
    private function peek(string $id): array
    {
        $html = (string) $this->get($this->base."/portal/book.php?id={$id}");
        if (! preg_match('#<title>([^<]+)#i', $html, $m)) {
            return [null, null];
        }
        $title = trim((string) preg_replace('/^\s*E-D[əe]rslik\s*-\s*/ui', '', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $grade = preg_match('/\b(1[01]|[1-9])\b/u', $title, $gm) ? (int) $gm[1] : null;
        $subject = trim((string) preg_replace('/[\s-]*\b(1[01]|[1-9])\b.*$/u', '', preg_replace('/\s*\(.*?\)\s*/u', ' ', $title)));

        return [$this->subjectKey($subject), $grade];
    }

    private function ingestBook(string $id, string $subjectKey, EpubExtractor $extractor, OpenRouterService $ai): ?int
    {
        $tmp = tempnam(sys_get_temp_dir(), 'edu').'.epub';
        try {
            $body = $this->get($this->base."/books/{$id}/{$id}.epub", 120);
            if ($body === null || strlen($body) < 1000) {
                throw new \RuntimeException('empty EPUB download');
            }
            file_put_contents($tmp, $body);

            $r = $extractor->parse($tmp);
            $pages = $r['pages'];

            // Scanned pages have no HTML text — OCR their page scans with Gemini.
            $scanned = array_values(array_filter(
                array_keys($pages),
                fn ($i) => $pages[$i]['text'] === '' && $pages[$i]['image'] !== null,
            ));
            if ($scanned !== [] && ! $this->option('no-ocr')) {
                $pages = $this->ocrPages($tmp, $pages, $scanned, $extractor, $ai);
            }

            $chapters = $extractor->assembleChapters($pages, $r['sections']);

            // Nothing usable — don't store an "available but empty" book (would show
            // "0 mövzu" on the chip and inject a blank topic list). Scanned-only books
            // reach here under --no-ocr; re-run with OCR to backfill.
            if (($r['topics'] ?? []) === [] && $chapters === []) {
                $this->warn("  ! skipped book {$id}: no topics or lesson text extracted"
                    .($this->option('no-ocr') ? ' (--no-ocr; scanned book needs OCR)' : ''));

                return null;
            }

            return DB::transaction(function () use ($id, $subjectKey, $r, $chapters) {
                $book = CurriculumBook::updateOrCreate(
                    ['source_id' => $id],
                    [
                        'curriculum' => config('curriculum.source'),
                        'subject_key' => $subjectKey,
                        'grade' => $r['grade'] ?? 0,
                        'title' => $r['title'],
                        'authors' => $r['authors'],
                        'publisher' => $r['publisher'],
                        'isbn' => $r['isbn'],
                        'description' => $r['description'],
                        'topics' => $r['topics'],
                        'ingested_at' => now(),
                    ],
                );

                $book->chapters()->delete();
                foreach ($chapters as $i => $c) {
                    $book->chapters()->create([
                        'section' => $c['section'],
                        'title' => $c['title'],
                        'position' => $i + 1,
                        'text' => $c['text'],
                    ]);
                }

                return count($chapters);
            });
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * OCR the scanned pages (Gemini vision), in batches, filling their text.
     *
     * @param  array<int, array{href: string, text: string, image: ?string}>  $pages
     * @param  array<int, int>  $scanned  indexes of pages that need OCR
     * @return array<int, array{href: string, text: string, image: ?string}>
     */
    private function ocrPages(string $epubPath, array $pages, array $scanned, EpubExtractor $extractor, OpenRouterService $ai): array
    {
        $batch = max(1, (int) $this->option('ocr-batch'));

        $this->line('  OCR: '.count($scanned).' scanned page(s) in batches of '.$batch);
        $bar = $this->output->createProgressBar(count($scanned));

        foreach (array_chunk($scanned, $batch) as $chunk) {
            // Read only this batch's page scans — holding every page's binary at once
            // OOMs on graphics-heavy (e.g. informatics) books with hundreds of images.
            $bins = $extractor->entryBinaries($epubPath, array_map(fn ($i) => $pages[$i]['image'], $chunk));

            $images = [];
            $map = [];
            foreach ($chunk as $idx) {
                $entry = $pages[$idx]['image'];
                if (isset($bins[$entry])) {
                    $map[] = $idx;
                    $images[] = $bins[$entry];
                }
            }
            if ($images !== []) {
                try {
                    $texts = $ai->ocrPages($images, 'Azerbaijani');
                    foreach ($map as $k => $idx) {
                        $pages[$idx]['text'] = $texts[$k] ?? '';
                    }
                } catch (Throwable $e) {
                    $this->warn('  ! OCR batch failed: '.$e->getMessage());
                }
            }
            unset($bins, $images);
            gc_collect_cycles();
            $bar->advance(count($chunk));
            usleep(300_000);
        }
        $bar->finish();
        $this->newLine();

        return $pages;
    }

    private function subjectKey(string $subject): ?string
    {
        return config('curriculum.subject_map')[mb_strtolower(trim($subject))] ?? null;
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

    private function get(string $url, int $timeout = 30): ?string
    {
        $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Portfelim curriculum ingest)'])
            ->timeout($timeout)
            ->retry(2, 1500)
            ->get($url);

        return $res->successful() ? $res->body() : null;
    }
}
