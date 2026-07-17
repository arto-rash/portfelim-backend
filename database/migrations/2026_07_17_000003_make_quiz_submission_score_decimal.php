<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Matching/ordering award proportional partial credit, so the
        // auto-graded score is no longer a whole number.
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->decimal('score', 8, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('quiz_submissions', function (Blueprint $table) {
            $table->integer('score')->default(0)->change();
        });
    }
};
