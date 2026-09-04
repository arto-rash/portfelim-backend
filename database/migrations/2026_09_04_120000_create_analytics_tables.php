<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cookieless analytics: one raw row per event, aggregated on read.
 *
 * Volume is small enough that a single events table beats maintaining
 * rollups. `day` is the calendar day in the reporting zone (Asia/Baku),
 * stamped at ingest so range queries never need timezone arithmetic in SQL —
 * which is also what keeps them identical on Postgres and SQLite.
 *
 * `analytics_salts` holds one random salt per rotation period; the visitor
 * hash is derived from it, and pruning the old rows is what makes past
 * hashes unlinkable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_salts', function (Blueprint $table) {
            $table->string('period_key', 10)->primary();
            $table->string('salt', 64);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('analytics_events', function (Blueprint $table) {
            $table->id();
            $table->string('site', 16);
            $table->string('event', 32)->default('pageview');
            $table->string('path', 512);
            $table->string('referrer_host', 255)->nullable();
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('visitor_hash', 64);
            $table->string('session_id', 26);
            // Set when the hit carried a valid bearer token; null on delete
            // because the row is an audience count, not a user record.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('device', 16)->nullable();
            $table->string('browser', 32)->nullable();
            $table->string('os', 32)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('region', 64)->nullable();
            $table->string('city', 64)->nullable();
            $table->string('language', 16)->nullable();
            $table->unsignedSmallInteger('screen_width')->nullable();
            // Custom events only (e.g. contact_reveal → {slug}); pageviews
            // carry nothing here.
            $table->json('props')->nullable();
            $table->date('day');
            $table->timestamp('occurred_at');

            $table->index(['site', 'day']);
            // The session lookup at ingest: latest event for this visitor.
            $table->index(['site', 'visitor_hash', 'occurred_at']);
            $table->index(['site', 'day', 'path']);
            $table->index('session_id');
            $table->index('event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_events');
        Schema::dropIfExists('analytics_salts');
    }
};
