<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Figures beyond the one under the prompt: one per answer option ("which
 * graph shows y = x²?"), aligned with `options`; and one for the answer key
 * only (the graph with its roots marked), never shown before answering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->json('option_figures')->nullable()->after('options');
            $table->json('answer_figure')->nullable()->after('answer');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn(['option_figures', 'answer_figure']);
        });
    }
};
