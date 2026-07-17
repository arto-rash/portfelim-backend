<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->string('subject')->nullable()->after('title');
            $table->string('grade')->nullable()->after('subject');
            $table->string('curriculum')->nullable()->after('grade');
            // diagnostic | formative | summative | exam_prep | homework | competition
            $table->string('assessment_type')->nullable()->after('curriculum');
            // easy | medium | hard | olympiad
            $table->string('difficulty')->nullable()->after('assessment_type');
            // Requested balance: {counts: {mcq: n, ...}, bloom: {remember: %, ...}}
            $table->json('blueprint')->nullable()->after('difficulty');
        });
    }

    public function down(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->dropColumn(['subject', 'grade', 'curriculum', 'assessment_type', 'difficulty', 'blueprint']);
        });
    }
};
