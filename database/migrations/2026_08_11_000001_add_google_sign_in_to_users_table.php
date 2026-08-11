<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google sign-in.
 *
 * `google_id` is Google's stable subject claim rather than the email: people
 * change the address on a Google account, and matching on email alone would
 * silently hand one person's account to whoever inherits their old address.
 *
 * `password` becomes nullable because an account created through Google has
 * none. Hash::check() against null is never reached — the password login path
 * rejects a passwordless account before it gets that far — but the column has
 * to allow it or the insert fails.
 *
 * Additive: no existing row changes, and every existing account keeps its
 * password login exactly as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id')->nullable()->unique()->after('email');
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_id']);
            $table->dropColumn('google_id');
            // Not reverted to NOT NULL: any account created through Google has
            // no password, so the constraint could not be satisfied.
        });
    }
};
