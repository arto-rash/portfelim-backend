<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a set being made has got to, for the waiting screen:
     * {stage: plan|write|pictures|check, done, total}. Null when not known.
     */
    public function up(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->json('progress')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->dropColumn('progress');
        });
    }
};
