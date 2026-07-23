<?php

namespace App\Console\Commands;

use App\Models\CurriculumChapter;
use App\Services\Embedder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Backfills LocRet-small embeddings for curriculum chapters so semantic
 * retrieval (pgvector) can rank them. Idempotent: embeds only chapters missing
 * a vector unless --force. Run after `curriculum:ingest` (and once after the
 * pgvector migration to embed the already-ingested corpus).
 */
class CurriculumEmbedCommand extends Command
{
    protected $signature = 'curriculum:embed
        {--force : re-embed every chapter, not just the missing ones}
        {--book= : limit to one source_id}
        {--batch=32 : chapters per embedding request}';

    protected $description = 'Embed curriculum chapters with LocRet-small for semantic retrieval';

    public function handle(Embedder $embedder): int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('curriculum:embed requires Postgres (pgvector).');

            return self::FAILURE;
        }
        if (! $embedder->enabled()) {
            $this->error('EMBED_URL is not set — start the embed sidecar and configure EMBED_URL first.');

            return self::FAILURE;
        }

        $batch = max(1, (int) $this->option('batch'));

        $query = CurriculumChapter::query()->orderBy('id');
        if ($book = $this->option('book')) {
            $query->whereHas('book', fn ($w) => $w->where('source_id', (string) $book));
        }
        if (! $this->option('force')) {
            $query->whereNull('embedding');
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->info('Nothing to embed — all chapters already have vectors.');

            return self::SUCCESS;
        }

        $this->info("Embedding $total chapter(s) with LocRet-small…");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $done = 0;
        $failed = 0;

        // chunkById is safe here: it walks forward by id, and setting `embedding`
        // (which removes rows from the default whereNull filter) never rewinds it.
        $query->chunkById($batch, function ($chapters) use ($embedder, $bar, &$done, &$failed) {
            $texts = $chapters
                ->map(fn ($c) => mb_substr(trim(($c->title ?? '')."\n".($c->text ?? '')), 0, 4000))
                ->values()
                ->all();

            try {
                $vectors = $embedder->embed($texts, 'document');
            } catch (Throwable $e) {
                $failed += count($texts);
                $this->newLine();
                $this->warn('  ! batch failed: '.$e->getMessage());
                $bar->advance(count($texts));

                return true; // keep going
            }

            foreach ($chapters->values() as $i => $chapter) {
                if (! isset($vectors[$i]) || ! is_array($vectors[$i]) || $vectors[$i] === []) {
                    $failed++;

                    continue;
                }
                DB::table('curriculum_chapters')
                    ->where('id', $chapter->id)
                    ->update(['embedding' => Embedder::toVectorLiteral($vectors[$i])]);
                $done++;
            }

            $bar->advance($chapters->count());
        });

        $bar->finish();
        $this->newLine();
        $this->info("Done. Embedded $done chapter(s)".($failed > 0 ? ", $failed skipped/failed." : '.'));

        return self::SUCCESS;
    }
}
