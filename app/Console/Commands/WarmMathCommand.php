<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\QuestionSet;
use App\Services\ExamExport;
use App\Support\ExamMarkup;
use App\Support\MathImages;
use Illuminate\Console\Command;

/**
 * Pre-render the formulas of every finished exam and material into the
 * MathImages cache, so content made before the cache existed downloads as
 * fast as new content. New and edited content is warmed automatically
 * (WarmMathImages); this is for the backlog. Safe to re-run: cached formulas
 * are skipped.
 */
class WarmMathCommand extends Command
{
    protected $signature = 'math:warm';

    protected $description = 'Render every exam and material formula into the export cache';

    public function handle(): int
    {
        $latex = [];
        QuestionSet::where('status', QuestionSet::STATUS_COMPLETED)->with('questions')->chunkById(50, function ($sets) use (&$latex) {
            array_push($latex, ...ExamExport::latexIn($sets));
        });
        Material::where('status', Material::STATUS_COMPLETED)->select(['id', 'content'])->chunkById(50, function ($materials) use (&$latex) {
            foreach ($materials as $m) {
                array_push($latex, ...ExamMarkup::latexInMarkdown($m->content));
            }
        });
        $latex = array_values(array_unique(array_map('trim', $latex)));

        $started = microtime(true);
        MathImages::prefetch($latex);
        $failed = count(array_filter($latex, fn ($l) => MathImages::get($l) === null));

        $this->info(sprintf('%d formulas, %d not renderable, %.1fs', count($latex), $failed, microtime(true) - $started));

        return self::SUCCESS;
    }
}
