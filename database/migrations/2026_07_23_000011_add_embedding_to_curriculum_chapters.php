<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Semantic retrieval (pgvector) is Postgres-only; SQLite tests fall back to
        // the trigram/LIKE matcher and never see this column.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

        if (! $this->hasColumn('curriculum_chapters', 'embedding')) {
            // LocRet-small emits 384-dim vectors. Backfill with `curriculum:embed`.
            DB::statement('ALTER TABLE curriculum_chapters ADD COLUMN embedding vector(384)');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if ($this->hasColumn('curriculum_chapters', 'embedding')) {
            DB::statement('ALTER TABLE curriculum_chapters DROP COLUMN embedding');
        }
    }

    private function hasColumn(string $table, string $column): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $column],
        ) !== null;
    }
};
