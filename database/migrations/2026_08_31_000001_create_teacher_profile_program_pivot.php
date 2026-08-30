<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preparation programs, as a pivot — same shape and reasoning as the
 * subject/grade/language/daypart pivots: the public directory filters on it,
 * so it wants an indexed exact join.
 *
 * Purely additive. A teacher with no rows has simply not stated a program —
 * ordinary school-subject tutoring needs none, and publishing never requires
 * one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_profile_program', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            // One of the slugs under config('teaching.program_groups').
            $table->string('program');

            $table->unique(['teacher_profile_id', 'program']);
            $table->index('program');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_profile_program');
    }
};
