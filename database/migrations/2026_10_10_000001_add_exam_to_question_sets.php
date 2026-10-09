<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The standardized exam a test was written for (a config/exams.php slug,
 * e.g. "ielts" or "buraxilis-11"). Null for an ordinary school-subject
 * test; older sets that wrote "SAT" into curriculum keep it there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->string('exam', 50)->nullable()->after('curriculum');
        });
    }

    public function down(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->dropColumn('exam');
        });
    }
};
