<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fuzzy topic matching uses trigram similarity — Postgres only. The test
        // suite runs on SQLite, so guard the extension + GIN index by driver.
        $isPg = DB::connection()->getDriverName() === 'pgsql';

        if ($isPg) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        }

        Schema::create('curriculum_chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('curriculum_book_id')->constrained()->cascadeOnDelete();
            $table->string('section')->nullable(); // "1.1"
            $table->string('title');
            $table->unsignedInteger('position')->default(0);
            $table->longText('text');
            $table->timestamps();
        });

        if ($isPg) {
            DB::statement('CREATE INDEX curriculum_chapters_title_trgm ON curriculum_chapters USING gin (title gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('curriculum_chapters');
    }
};
