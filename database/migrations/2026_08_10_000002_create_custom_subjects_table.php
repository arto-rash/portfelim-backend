<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subjects teachers added themselves.
 *
 * config/teaching.php stays the curated list; this holds everything a teacher
 * needed that the list did not have. Both are served as one vocabulary by
 * GET /api/public/taxonomy, so a custom subject filters and links exactly like
 * a built-in one.
 *
 * Deliberately a table and not a free-text column on the pivot: the whole point
 * of the pivot was an exact indexed join, and the directory has to be able to
 * offer "Şahmat" as a filter option, which means it must be enumerable.
 *
 * The slug is the URL segment (/teachers/sahmat), so it is ASCII-folded from
 * the label once, at creation, and then never derived again — a slug that
 * changed under a library update would break an indexed URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_subjects', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            // Shown as typed (capitalised); not translated, because only the
            // teacher who added it knows what it means in another language.
            $table->string('label');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_subjects');
    }
};
