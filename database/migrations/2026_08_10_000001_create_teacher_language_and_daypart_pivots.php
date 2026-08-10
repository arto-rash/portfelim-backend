<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teaching languages and availability, as pivots.
 *
 * Same shape as teacher_profile_subject / teacher_profile_grade, and for the
 * same reason: both are filtered on in the public directory, so they want an
 * indexed exact join rather than a LIKE over a JSON column.
 *
 * Purely additive — two new tables, nothing existing is touched. A teacher who
 * has not set either simply has no rows, which reads as "not stated" rather
 * than "unavailable"; the directory filters accordingly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_profile_language', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            // One of config('teaching.languages') — the medium of instruction.
            $table->string('language');

            $table->unique(['teacher_profile_id', 'language']);
            $table->index('language');
        });

        Schema::create('teacher_profile_daypart', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            // One of config('teaching.dayparts'): seher / gunorta / axsam.
            $table->string('daypart');

            $table->unique(['teacher_profile_id', 'daypart']);
            $table->index('daypart');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_profile_daypart');
        Schema::dropIfExists('teacher_profile_language');
    }
};
