<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data migration: the free-text "hirer" role becomes "staff", and each former
 * hirer gets a real organization (qurum) entity backfilled from their
 * `users.organization` string, with their job posts re-scoped to it.
 * Query-builder only (no models) and idempotent (skips users who already own
 * an organization) so re-running against a partially migrated DB is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'hirer')->update(['role' => 'staff']);

        $staff = DB::table('users')->where('role', 'staff')->get(['id', 'name', 'organization']);

        foreach ($staff as $user) {
            if (DB::table('organizations')->where('owner_id', $user->id)->exists()) {
                continue;
            }

            $orgId = DB::table('organizations')->insertGetId([
                'owner_id' => $user->id,
                'name' => $user->organization ?: $user->name,
                'slug' => $this->uniqueSlug($user->organization ?: $user->name, $user->id),
                'invite_code' => $this->uniqueInviteCode(),
                'plan' => 'trial',
                'plan_until' => now()->addDays(30),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('organization_members')->insert([
                'organization_id' => $orgId,
                'user_id' => $user->id,
                'org_role' => 'admin',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('job_posts')
                ->where('user_id', $user->id)
                ->whereNull('organization_id')
                ->update(['organization_id' => $orgId]);
        }
    }

    public function down(): void
    {
        // Role rename is reversible; the created organizations are left in place
        // (dropping the tables via the schema migrations removes them).
        DB::table('users')->where('role', 'staff')->update(['role' => 'hirer']);
    }

    private function uniqueSlug(string $name, int $fallbackId): string
    {
        $base = Str::slug($name) ?: 'qurum-'.$fallbackId;

        $slug = $base;
        for ($i = 2; DB::table('organizations')->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    private function uniqueInviteCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::table('organizations')->where('invite_code', $code)->exists());

        return $code;
    }
};
