<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            // Time limit for one attempt, in minutes (null = untimed). The
            // attempt clock starts at the submission row's created_at.
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropColumn('duration_minutes');
        });
    }
};
