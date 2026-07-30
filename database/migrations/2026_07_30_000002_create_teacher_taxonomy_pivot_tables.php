<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subjects and grades as indexed pivots rather than JSON columns.
 *
 * The old `subjects` text column was matched with
 * `lower(coalesce(subjects,'')) like '%...%'` — a full scan that also matched
 * the JSON punctuation. With a fixed taxonomy (config/teaching.php) an indexed
 * join is both faster and exact, which the directory's real filters need.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_profile_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            $table->string('subject');

            $table->unique(['teacher_profile_id', 'subject']);
            $table->index('subject');
        });

        Schema::create('teacher_profile_grade', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            // String, not int: 'universitet' shares the column with '1'..'11'.
            $table->string('grade');

            $table->unique(['teacher_profile_id', 'grade']);
            $table->index('grade');
        });

        Schema::create('teacher_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            // One of config('teaching.modes'). A row existing IS the teacher
            // offering that mode, so there is no separate "enabled" flag.
            $table->string('mode');
            $table->decimal('price_azn', 8, 2);
            $table->timestamps();

            $table->unique(['teacher_profile_id', 'mode']);
            $table->index('price_azn');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_rates');
        Schema::dropIfExists('teacher_profile_grade');
        Schema::dropIfExists('teacher_profile_subject');
    }
};
