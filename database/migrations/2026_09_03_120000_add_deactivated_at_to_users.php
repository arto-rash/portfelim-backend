<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deactivation: the reversible alternative to deleting an account.
 *
 * A timestamp rather than a boolean, because "when were they deactivated"
 * is the question that gets asked afterwards and a flag cannot answer it.
 * Null means active, which keeps every existing row correct without a
 * backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable()->after('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deactivated_at');
        });
    }
};
