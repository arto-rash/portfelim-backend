<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Topic matching uses trigram similarity — Postgres only. Tests run on
        // SQLite, so guard the extension + GIN index by driver (as curriculum does).
        $isPg = DB::connection()->getDriverName() === 'pgsql';

        if ($isPg) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        }

        Schema::create('exemplar_questions', function (Blueprint $table) {
            $table->id();
            $table->string('source')->index(); // dataset id, e.g. az-college-questions
            $table->string('subject_key')->nullable()->index(); // best-effort canonical key
            $table->unsignedTinyInteger('grade')->nullable();
            $table->string('type', 16); // mcq | open
            $table->text('prompt');
            $table->json('options')->nullable(); // mcq choices
            $table->text('answer')->nullable(); // correct option / short answer
            $table->string('topic')->nullable(); // chapter — paragraph, for matching
            $table->timestamps();
        });

        if ($isPg) {
            DB::statement('CREATE INDEX exemplar_questions_prompt_trgm ON exemplar_questions USING gin (prompt gin_trgm_ops)');
            DB::statement('CREATE INDEX exemplar_questions_topic_trgm ON exemplar_questions USING gin (topic gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exemplar_questions');
    }
};
