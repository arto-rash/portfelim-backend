<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing in the teacher's own unit — saat, dərs or ay — instead of forcing
 * everything into per-hour.
 *
 * `hourly_azn` is the normalized equivalent every comparison runs on
 * (price filters, cheapest-first sort, the "from" figure). A plain column
 * written on save rather than a DB generated column, so the sqlite test
 * suite and the pg production database behave identically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_rates', function (Blueprint $table) {
            $table->string('unit')->default('hour')->after('mode');
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('price_azn');
            $table->unsignedSmallInteger('lessons_per_month')->nullable()->after('duration_minutes');
            $table->decimal('hourly_azn', 8, 2)->nullable()->after('lessons_per_month')->index();
        });

        // Every existing rate was hourly by definition of the old schema.
        DB::table('teacher_rates')->update(['unit' => 'hour', 'hourly_azn' => DB::raw('price_azn')]);
    }

    public function down(): void
    {
        Schema::table('teacher_rates', function (Blueprint $table) {
            $table->dropColumn(['unit', 'duration_minutes', 'lessons_per_month', 'hourly_azn']);
        });
    }
};
