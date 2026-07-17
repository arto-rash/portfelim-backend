<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\Question;
use App\Support\ExamMarkup;
use Illuminate\Console\Command;

/**
 * One-off repair for content generated before the decode fix: LaTeX commands
 * whose lone backslash json_decode read as an escape (\frac -> form feed, …).
 * Idempotent — safe to re-run. Use --dry to preview counts.
 */
class RepairLatexCommand extends Command
{
    protected $signature = 'exam:repair-latex {--dry : Report what would change without saving}';

    protected $description = 'Restore LaTeX commands corrupted into control characters in stored questions/materials';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $questions = 0;
        $materials = 0;

        Question::query()->chunkById(200, function ($chunk) use (&$questions, $dry) {
            foreach ($chunk as $q) {
                $changed = false;
                foreach (['prompt', 'passage', 'answer', 'explanation'] as $col) {
                    $q->{$col} = $this->fixDeep($q->{$col}, $changed);
                }
                $q->options = $this->fixDeep($q->options, $changed);
                $q->meta = $this->fixDeep($q->meta, $changed);

                if ($changed) {
                    $questions++;
                    $dry || $q->save();
                }
            }
        });

        Material::query()->chunkById(200, function ($chunk) use (&$materials, $dry) {
            foreach ($chunk as $m) {
                $changed = false;
                foreach (['content', 'content_html'] as $col) {
                    if (isset($m->{$col})) {
                        $m->{$col} = $this->fixDeep($m->{$col}, $changed);
                    }
                }
                if ($changed) {
                    $materials++;
                    $dry || $m->save();
                }
            }
        });

        $this->info(($dry ? '[dry-run] ' : '')."Repaired {$questions} question(s) and {$materials} material(s).");

        return self::SUCCESS;
    }

    /** Recursively repair every string in a scalar / array (options, meta, pairs). */
    private function fixDeep(mixed $value, bool &$changed): mixed
    {
        if (is_string($value)) {
            $fixed = ExamMarkup::fixMathControlChars($value);
            if ($fixed !== $value) {
                $changed = true;
            }

            return $fixed;
        }

        if (is_array($value)) {
            return array_map(fn ($v) => $this->fixDeep($v, $changed), $value);
        }

        return $value;
    }
}
