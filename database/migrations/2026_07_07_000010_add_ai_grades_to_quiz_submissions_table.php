<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->json('ai_grades')->nullable()->after('grades');     // {question_id: points}
            $table->json('ai_feedback')->nullable()->after('ai_grades'); // {question_id: text}
            $table->string('ai_grade_status')->nullable()->after('ai_feedback'); // queued|done|failed; null = not applicable
        });
    }

    public function down(): void
    {
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->dropColumn(['ai_grades', 'ai_feedback', 'ai_grade_status']);
        });
    }
};
