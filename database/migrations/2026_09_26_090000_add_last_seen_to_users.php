<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When someone was last here, kept on the user row.
 *
 * The admin page used to read this from the `sessions` table, but the API
 * authenticates with Sanctum bearer tokens (and production sessions are
 * cookie-backed), so that table never held a user's row and everyone showed
 * as "never signed in". Tokens are no substitute on their own either:
 * logging out deletes them. The columns are refreshed whenever a token
 * authenticates (see AppServiceProvider).
 *
 * Backfilled from the tokens that still exist, so current users do not start
 * out blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable()->after('deactivated_at');
            $table->string('last_ip', 45)->nullable()->after('last_seen_at');
            $table->text('last_user_agent')->nullable()->after('last_ip');
        });

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->selectRaw('tokenable_id, MAX(COALESCE(last_used_at, created_at)) AS seen')
            ->groupBy('tokenable_id')
            ->get()
            ->each(fn ($row) => DB::table('users')
                ->where('id', $row->tokenable_id)
                ->update(['last_seen_at' => $row->seen]));
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_seen_at', 'last_ip', 'last_user_agent']);
        });
    }
};
