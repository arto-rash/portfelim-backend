<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Questions no longer carry a curriculum "standard" code or an estimated
 * "minutes" (2026-10-06): teachers saw them as unexplained noise under every
 * question. The AI stops producing them and nothing shows them; this clears
 * the values already stored, including inside undo-refine snapshots.
 *
 * Row by row through the query builder so it runs the same on Postgres and
 * SQLite. Not reversible — the values are gone, by design.
 */
return new class extends Migration
{
    private const KEYS = ['standard', 'minutes'];

    public function up(): void
    {
        DB::table('questions')->whereNotNull('meta')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $meta = json_decode($row->meta, true);
                if (! is_array($meta) || ! Arr::hasAny($meta, self::KEYS)) {
                    continue;
                }
                $meta = Arr::except($meta, self::KEYS);
                DB::table('questions')->where('id', $row->id)->update(['meta' => $meta === [] ? null : json_encode($meta)]);
            }
        });

        DB::table('question_sets')->whereNotNull('previous_questions')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $snapshot = json_decode($row->previous_questions, true);
                if (! is_array($snapshot)) {
                    continue;
                }
                $changed = false;
                foreach ($snapshot as &$q) {
                    if (is_array($q['meta'] ?? null) && Arr::hasAny($q['meta'], self::KEYS)) {
                        $q['meta'] = Arr::except($q['meta'], self::KEYS) ?: null;
                        $changed = true;
                    }
                }
                unset($q);
                if ($changed) {
                    DB::table('question_sets')->where('id', $row->id)->update(['previous_questions' => json_encode($snapshot)]);
                }
            }
        });
    }

    public function down(): void
    {
        // Nothing to restore: the retired values are deliberately discarded.
    }
};
