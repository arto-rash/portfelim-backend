<?php

namespace App\Jobs;

use App\Models\Material;
use App\Models\QuestionSet;
use App\Services\ExamExport;
use App\Support\ExamMarkup;
use App\Support\FigureImages;
use App\Support\MathImages;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Render an exam's or material's formulas — and an exam's figures — into
 * the MathImages / FigureImages caches in the background, right after it is
 * written — so the teacher's first PDF/Word
 * download doesn't wait on the renderer at all. Best effort: a formula that
 * fails here is simply fetched again (in parallel) at download time.
 */
class WarmMathImages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $kind, public int $id) {}

    public static function forSet(QuestionSet $set): void
    {
        self::dispatch('set', $set->id)->afterCommit();
    }

    public static function forMaterial(Material $material): void
    {
        self::dispatch('material', $material->id)->afterCommit();
    }

    public function handle(): void
    {
        // A queue worker lives for hours; don't let one job's copies pile up.
        MathImages::flushMemory();

        if ($this->kind === 'set') {
            $set = QuestionSet::with('questions')->find($this->id);
            if ($set) {
                MathImages::prefetch(ExamExport::latexIn([$set]));
                // Figures too (graphs, solids, plane shapes), so a teacher who
                // edited one by hand doesn't wait on the renderer at download.
                FigureImages::flushMemory();
                FigureImages::prefetch($set->questions->flatMap(fn ($q) => array_filter([$q->figure, $q->answer_figure, ...($q->option_figures ?? [])]))->values()->all());
                FigureImages::flushMemory();
            }
        } elseif ($this->kind === 'material') {
            $material = Material::find($this->id);
            if ($material) {
                MathImages::prefetch(ExamMarkup::latexInMarkdown($material->content));
            }
        }

        MathImages::flushMemory();
    }
}
