<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paper exams: a quiz written on paper (quizzes.paper), its printed answer
 * sheets (each with its own code in a QR code, its variant, and the student's
 * name when printed for one), and on each submission the sheet it came from
 * and the straightened photo it was read from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->boolean('paper')->default(false);
        });

        Schema::create('answer_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quiz_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_set_id')->constrained()->cascadeOnDelete();
            $table->string('code', 12)->unique();
            $table->unsignedInteger('number');
            $table->string('student_name')->nullable();
            $table->timestamps();
        });

        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->foreignId('answer_sheet_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scan_path')->nullable();
            $table->json('scan_read')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('answer_sheet_id');
            $table->dropColumn(['scan_path', 'scan_read']);
        });
        Schema::dropIfExists('answer_sheets');
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropColumn('paper');
        });
    }
};
