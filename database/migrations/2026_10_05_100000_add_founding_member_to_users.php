<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Founding teachers: the first teachers to publish a profile (Teachers' Day
 * 2026 offer). Their number is their place in line, and it is also the lock:
 * the unique index is what stops two teachers publishing at the same moment
 * from both becoming number 25 (see App\Services\FoundingMembers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('founding_member_no')->nullable()->unique()->after('last_user_agent');
            $table->timestamp('founding_member_at')->nullable()->after('founding_member_no');
            // When the welcome mail went out — so it is sent exactly once,
            // whether by the publish itself or by `founding:welcome` later.
            $table->timestamp('founding_welcomed_at')->nullable()->after('founding_member_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['founding_member_no']);
            $table->dropColumn(['founding_member_no', 'founding_member_at', 'founding_welcomed_at']);
        });
    }
};
