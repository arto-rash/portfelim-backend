<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refining an exam with AI rewrites every question, so the set keeps one step of
 * history: the questions exactly as they were before the last refine. That is
 * what makes "undo" possible, and what a failed refine is restored from — a
 * teacher must never lose a finished exam to a prompt that went wrong.
 *
 * One step only. A full revision table would be a different feature; this is the
 * safety net that makes the button safe to press.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->json('previous_questions')->nullable()->after('instructions');
            $table->text('refine_instruction')->nullable()->after('previous_questions');
        });
    }

    public function down(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->dropColumn(['previous_questions', 'refine_instruction']);
        });
    }
};
