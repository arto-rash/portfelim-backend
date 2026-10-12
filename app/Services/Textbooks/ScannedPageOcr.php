<?php

namespace App\Services\Textbooks;

use App\Services\OpenRouterService;
use Throwable;

/**
 * Text for scanned (image-only) textbook pages, cheapest first:
 *   tesseract – free local OCR only;
 *   ai        – every page to the AI (OpenRouterService::ocrPages, paid);
 *   hybrid    – Tesseract first; only pages it reads poorly (low mean word
 *               confidence) or formula-heavy math/physics/chemistry pages
 *               (fractions, powers, many "=") go to the AI.
 */
class ScannedPageOcr
{
    public const MODES = ['tesseract', 'ai', 'hybrid'];

    public function __construct(private TesseractOcr $tesseract, private OpenRouterService $ai) {}

    public function tesseract(): TesseractOcr
    {
        return $this->tesseract;
    }

    /**
     * Why a Tesseract result should be redone by the AI (null = keep it).
     */
    public static function aiReason(string $text, float $conf, ?string $subjectKey): ?string
    {
        $cfg = (array) config('curriculum.ocr_hybrid');
        $chars = mb_strlen((string) preg_replace('/\s+/u', '', $text));
        if ($chars < (int) ($cfg['min_text_chars'] ?? 80)) {
            return null; // a picture / blank page: nothing worth paying for
        }
        if ($conf < (float) ($cfg['min_conf'] ?? 60)) {
            return 'low confidence '.$conf;
        }
        if (in_array($subjectKey, (array) ($cfg['formula_subjects'] ?? []), true)) {
            $letters = max(1, preg_match_all('/\p{L}/u', $text));
            $symbols = preg_match_all('/[\d=+\-−×÷*\/^√∑∫π<>≤≥±%|()\[\]{}]/u', $text);
            $equals = substr_count($text, '=');
            if ($conf < (float) ($cfg['formula_min_conf'] ?? 75)) {
                return 'formula page, confidence '.$conf;
            }
            if ($symbols / $letters > (float) ($cfg['formula_symbol_ratio'] ?? 0.12) || $equals >= (int) ($cfg['formula_equals'] ?? 4)) {
                return 'formula-heavy';
            }
        }

        return null;
    }

    /**
     * Fill the scanned pages' text.
     *
     * @param  array<int, array{href: string, text: string, image: ?string}>  $pages
     * @param  array<int, int>  $scanned  page indexes to OCR
     * @param  callable(string): ?string  $image  loads a page's image (jpeg/png bytes) by its ref
     * @param  array{mode: string, subject: ?string, tess_lang: string, ai_lang: string, batch?: int, dry_run?: bool, sample?: int}  $o
     * @param  callable(string): void  $log
     * @return array{pages: array, stats: array{scanned: int, tesseract: int, ai: int, ai_cost: float, estimated: bool}}
     */
    public function run(array $pages, array $scanned, callable $image, array $o, callable $log): array
    {
        $mode = $o['mode'];
        $stats = ['scanned' => count($scanned), 'tesseract' => 0, 'ai' => 0, 'ai_cost' => 0.0, 'estimated' => false];
        if ($scanned === []) {
            return ['pages' => $pages, 'stats' => $stats];
        }

        if (! empty($o['dry_run'])) {
            return ['pages' => $pages, 'stats' => $this->estimate($pages, $scanned, $image, $o, $stats)];
        }

        $batch = max(1, (int) ($o['batch'] ?? 6));
        $queue = []; // idx => image bytes, waiting for the AI
        $flush = function () use (&$queue, &$pages, &$stats, $o, $log) {
            if ($queue === []) {
                return;
            }
            try {
                $texts = $this->ai->ocrPages(array_values($queue), $o['ai_lang']);
                $stats['ai_cost'] += (float) ($this->ai->lastOcrUsage['cost'] ?? 0);
                foreach (array_keys($queue) as $k => $idx) {
                    if (($texts[$k] ?? '') !== '') {
                        $pages[$idx]['text'] = $texts[$k];
                    }
                }
                $stats['ai'] += count($queue);
            } catch (Throwable $e) {
                $log('  ! AI OCR batch failed (keeping Tesseract text): '.$e->getMessage());
            }
            $queue = [];
            usleep(300_000);
        };

        foreach ($scanned as $idx) {
            $bin = $image((string) $pages[$idx]['image']);
            if ($bin === null || $bin === '') {
                continue;
            }
            if ($mode === 'ai') {
                $queue[$idx] = $bin;
            } else {
                try {
                    $r = $this->tesseract->recognize($bin, $o['tess_lang']);
                    $pages[$idx]['text'] = $r['text'];
                    $stats['tesseract']++;
                    if ($mode === 'hybrid' && self::aiReason($r['text'], $r['conf'], $o['subject']) !== null) {
                        $queue[$idx] = $bin;
                    }
                } catch (Throwable $e) {
                    $log('  ! tesseract failed on '.$pages[$idx]['href'].': '.$e->getMessage());
                    if ($mode === 'hybrid') {
                        $queue[$idx] = $bin;
                    }
                }
            }
            unset($bin);
            if (count($queue) >= $batch) {
                $flush();
            }
        }
        $flush();

        return ['pages' => $pages, 'stats' => $stats];
    }

    /** Dry run: Tesseract a few evenly spread scanned pages (free) and extrapolate the AI share. */
    private function estimate(array $pages, array $scanned, callable $image, array $o, array $stats): array
    {
        $stats['estimated'] = true;
        if ($o['mode'] === 'ai') {
            $stats['ai'] = count($scanned);
        } elseif ($o['mode'] === 'hybrid') {
            $n = min(count($scanned), max(0, (int) ($o['sample'] ?? 6)));
            $sent = 0;
            $read = 0;
            for ($i = 0; $i < $n; $i++) {
                $idx = $scanned[(int) floor($i * count($scanned) / $n)];
                $bin = $image((string) $pages[$idx]['image']);
                if (! $bin) {
                    continue;
                }
                try {
                    $r = $this->tesseract->recognize($bin, $o['tess_lang']);
                    $read++;
                    $sent += self::aiReason($r['text'], $r['conf'], $o['subject']) !== null ? 1 : 0;
                } catch (Throwable) {
                    $read++;
                    $sent++;
                }
            }
            $stats['ai'] = $read > 0 ? (int) round(count($scanned) * $sent / $read) : count($scanned);
        }
        $stats['tesseract'] = $o['mode'] === 'ai' ? 0 : count($scanned);
        $stats['ai_cost'] = round($stats['ai'] * (float) config('curriculum.ai_cost_per_page', 0.0025), 4);

        return $stats;
    }
}
