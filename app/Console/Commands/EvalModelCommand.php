<?php

namespace App\Console\Commands;

use App\Services\OpenRouterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Scores the backbone generation model on a gold Azerbaijani MCQ benchmark
 * (TUMLU-mini, CC-BY — used for evaluation only, never training) and reports
 * accuracy per school subject. Tells us where the model is trustworthy for AZ
 * content and where grounding/routing matters most. Costs OpenRouter credits —
 * use --limit for a cheap sample. Streams rows from the HF datasets-server API.
 */
class EvalModelCommand extends Command
{
    protected $signature = 'eval:model
        {--dataset=jafarisbarov/TUMLU-mini : HF dataset id}
        {--config=azerbaijani : dataset config (language)}
        {--split=test : dataset split}
        {--limit=0 : stop after N questions (0 = all)}
        {--subjects= : comma-separated subjects to include}
        {--sleep=0 : ms to wait between questions (rate limiting)}';

    protected $description = 'Benchmark the backbone model on gold AZ MCQs (TUMLU-mini), per subject';

    public function handle(OpenRouterService $ai): int
    {
        if (empty(config('services.openrouter.key'))) {
            $this->error('OPENROUTER_API_KEY is not set.');

            return self::FAILURE;
        }

        $dataset = (string) $this->option('dataset');
        $config = (string) $this->option('config');
        $split = (string) $this->option('split');
        $limit = (int) $this->option('limit');
        $sleep = max(0, (int) $this->option('sleep')) * 1000;
        $only = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('subjects')))));

        $letters = ['A', 'B', 'C', 'D', 'E', 'F'];
        $stats = []; // subject => [correct, total, errors]
        $processed = 0;
        $offset = 0;
        $page = 100;

        $this->info('Scoring '.config('services.openrouter.model')." on $dataset [$config/$split]…");
        if ($limit > 0) {
            $this->line("  (sampling up to $limit questions)");
        }

        while (true) {
            $url = 'https://datasets-server.huggingface.co/rows?dataset='.urlencode($dataset)
                .'&config='.urlencode($config).'&split='.urlencode($split)."&offset=$offset&length=$page";

            $response = Http::timeout(60)->acceptJson()->get($url);
            if ($response->failed()) {
                $this->error('Dataset fetch failed: HTTP '.$response->status().' – '.$response->body());

                return self::FAILURE;
            }

            $rows = (array) $response->json('rows');
            if ($rows === []) {
                break;
            }
            $available = (int) $response->json('num_rows_total');

            foreach ($rows as $r) {
                $row = $r['row'] ?? [];
                $subject = (string) ($row['subject'] ?? 'Unknown');
                if ($only !== [] && ! in_array($subject, $only, true)) {
                    continue;
                }

                $choices = array_values(array_filter((array) ($row['choices'] ?? []), 'is_string'));
                $goldIndex = array_search(strtoupper(trim((string) ($row['answer'] ?? ''))), $letters, true);
                if (count($choices) < 2 || $goldIndex === false || $goldIndex >= count($choices)) {
                    continue;
                }

                $stats[$subject] ??= ['correct' => 0, 'total' => 0, 'errors' => 0];
                $pick = $ai->answerChoice((string) ($row['question'] ?? ''), $choices);
                $stats[$subject]['total']++;
                if ($pick === null) {
                    $stats[$subject]['errors']++;
                } elseif ($pick === (int) $goldIndex) {
                    $stats[$subject]['correct']++;
                }

                $processed++;
                if ($processed % 20 === 0) {
                    $this->line("  …$processed answered");
                }
                if ($sleep > 0) {
                    usleep($sleep);
                }
                if ($limit > 0 && $processed >= $limit) {
                    break 2;
                }
            }

            $offset += $page;
            if ($offset >= $available) {
                break;
            }
        }

        return $this->report($stats, $processed);
    }

    /**
     * @param  array<string, array{correct: int, total: int, errors: int}>  $stats
     */
    private function report(array $stats, int $processed): int
    {
        if ($processed === 0) {
            $this->warn('No questions scored.');

            return self::SUCCESS;
        }

        ksort($stats);
        $rows = [];
        $sumCorrect = 0;
        $sumTotal = 0;
        $sumErrors = 0;
        foreach ($stats as $subject => $s) {
            $acc = $s['total'] > 0 ? 100 * $s['correct'] / $s['total'] : 0;
            $rows[] = [$subject, "{$s['correct']}/{$s['total']}", sprintf('%.1f%%', $acc), $s['errors']];
            $sumCorrect += $s['correct'];
            $sumTotal += $s['total'];
            $sumErrors += $s['errors'];
        }
        $rows[] = ['---', '---', '---', '---'];
        $rows[] = [
            'OVERALL',
            "$sumCorrect/$sumTotal",
            sprintf('%.1f%%', $sumTotal > 0 ? 100 * $sumCorrect / $sumTotal : 0),
            $sumErrors,
        ];

        $this->newLine();
        $this->table(['Subject', 'Correct', 'Accuracy', 'Errors'], $rows);

        return self::SUCCESS;
    }
}
