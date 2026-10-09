<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photo check: a teacher photographs students' written tests and the AI
 * reads and grades them. A check is one batch (for one of the teacher's tests,
 * or for a test made elsewhere); a paper is one student's pages and what was
 * read from them. Papers of a Jabish test also become submissions of a quiz
 * marked `photo`, so they sit in that test's results.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->boolean('photo')->default(false);
        });

        Schema::create('photo_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_set_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('quiz_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('photo_papers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('photo_check_id')->constrained()->cascadeOnDelete();
            $table->string('student_name')->nullable();
            $table->json('images');
            $table->string('status', 20)->default('reading');
            $table->json('items')->nullable();
            $table->decimal('score', 8, 2)->nullable();
            $table->decimal('max_score', 8, 2)->nullable();
            $table->string('model')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('credits_spent')->default(0);
            $table->foreignId('quiz_submission_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_papers');
        Schema::dropIfExists('photo_checks');
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropColumn('photo');
        });
    }
};
