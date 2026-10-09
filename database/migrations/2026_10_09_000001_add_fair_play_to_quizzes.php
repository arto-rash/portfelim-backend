<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fair online quizzes: answer options and questions shuffled per student,
 * one attempt per student on a link, full-screen mode; and on each
 * submission the order that student saw and what the page noticed
 * (leaving it, pasting, leaving full screen).
 *
 * Existing quizzes keep behaving as before (all off); new shares turn
 * option shuffling on (QuizController::share).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->boolean('shuffle_options')->default(false);
            $table->boolean('shuffle_questions')->default(false);
            $table->boolean('one_attempt')->default(false);
            $table->boolean('fullscreen')->default(false);
        });

        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->json('layout')->nullable();
            $table->json('integrity')->nullable();
            $table->string('device', 64)->nullable();
            $table->index(['quiz_id', 'device']);
        });
    }

    public function down(): void
    {
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->dropIndex(['quiz_id', 'device']);
            $table->dropColumn(['layout', 'integrity', 'device']);
        });
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropColumn(['shuffle_options', 'shuffle_questions', 'one_attempt', 'fullscreen']);
        });
    }
};
