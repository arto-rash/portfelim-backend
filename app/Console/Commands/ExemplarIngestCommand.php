<?php

namespace App\Console\Commands;

use App\Models\ExemplarQuestion;
use App\Services\ExemplarBank;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Ingests real Azerbaijani exam questions from a public dataset (default:
 * hajili/az-college-questions) into the exemplar bank. These are attached to
 * generations as STYLE references. The dataset's own HF loader is broken (a
 * cast error between its two CSVs), so we pull + parse the raw CSVs ourselves.
 * Idempotent: a full reload replaces the source's rows unless --append.
 */
class ExemplarIngestCommand extends Command
{
    protected $signature = 'exemplars:ingest
        {--source=az-college-questions : which configured dataset to ingest}
        {--append : keep existing rows instead of replacing this source}
        {--limit=0 : cap rows per file (0 = all; for smoke tests)}';

    protected $description = 'Ingest real AZ exam questions into the exemplar bank (style references for generation)';

    public function handle(ExemplarBank $bank): int
    {
        $source = (string) $this->option('source');
        $urls = config("exemplars.sources.$source");
        if (! is_array($urls)) {
            $this->error("Unknown source \"$source\". Configure it in config/exemplars.php.");

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');

        if (! $this->option('append')) {
            $deleted = ExemplarQuestion::where('source', $source)->delete();
            $this->line("Cleared $deleted existing \"$source\" rows.");
        }

        $total = 0;
        foreach (['mcq' => $urls['mc'] ?? null, 'open' => $urls['open'] ?? null] as $type => $url) {
            if (! $url) {
                continue;
            }
            try {
                $total += $this->ingestCsv($bank, $source, $type, $url, $limit);
            } catch (Throwable $e) {
                $this->error("  ! failed to ingest $type from $url: ".$e->getMessage());
            }
        }

        $this->newLine();
        $this->info("Done. Exemplar bank now holds ".ExemplarQuestion::count()." questions ($total added this run).");

        return self::SUCCESS;
    }

    private function ingestCsv(ExemplarBank $bank, string $source, string $type, string $url, int $limit): int
    {
        $this->line("→ $type: $url");

        $tmp = tempnam(sys_get_temp_dir(), 'exemplar_');
        $body = Http::timeout(120)->get($url);
        if ($body->failed()) {
            throw new \RuntimeException('HTTP '.$body->status());
        }
        file_put_contents($tmp, $body->body());

        $handle = fopen($tmp, 'r');
        if (! $handle) {
            @unlink($tmp);
            throw new \RuntimeException('could not open downloaded file');
        }

        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            @unlink($tmp);
            throw new \RuntimeException('empty CSV');
        }
        $idx = array_flip(array_map('strval', $header));

        $col = function (array $row, string $name) use ($idx): string {
            return isset($idx[$name]) ? trim((string) ($row[$idx[$name]] ?? '')) : '';
        };

        $batch = [];
        $added = 0;
        $now = now();

        while (($row = fgetcsv($handle)) !== false) {
            if ($limit > 0 && $added >= $limit) {
                break;
            }

            $question = $col($row, 'question');
            if ($question === '') {
                continue;
            }

            $chapter = $col($row, 'chapter');
            $paragraph = $col($row, 'paragraph');
            $topic = trim($chapter.($paragraph !== '' && $paragraph !== $chapter ? ' — '.$paragraph : ''));
            $subjectKey = $bank->classify($chapter.' '.$paragraph.' '.$col($row, 'source')) ?: null;

            $options = null;
            $answer = null;

            if ($type === 'mcq') {
                $raw = [];
                for ($i = 1; $i <= 5; $i++) {
                    $raw[] = $col($row, "mc_answer$i");
                }
                $num = (int) $col($row, 'correct_answer_num');
                if ($num >= 1 && $num <= 5 && ($raw[$num - 1] ?? '') !== '') {
                    $answer = $raw[$num - 1];
                }
                $options = array_values(array_filter($raw, fn ($o) => $o !== ''));
                if (count($options) < 2) {
                    continue; // not a usable multiple-choice item
                }
            } else {
                $answer = $col($row, 'answer');
            }

            $batch[] = [
                'source' => $source,
                'subject_key' => $subjectKey,
                'grade' => null,
                'type' => $type,
                'prompt' => mb_substr($question, 0, 2000),
                'options' => $options !== null ? json_encode($options, JSON_UNESCAPED_UNICODE) : null,
                'answer' => $answer !== null ? mb_substr($answer, 0, 500) : null,
                'topic' => $topic !== '' ? mb_substr($topic, 0, 255) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $added++;

            if (count($batch) >= 500) {
                ExemplarQuestion::insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            ExemplarQuestion::insert($batch);
        }

        fclose($handle);
        @unlink($tmp);

        $this->line("  stored $added $type exemplar(s)");

        return $added;
    }
}
