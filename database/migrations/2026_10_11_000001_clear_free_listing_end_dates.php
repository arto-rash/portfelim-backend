<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Listing is free and never runs out, so the one-month end dates given at
 * publishing mean nothing and only confused the admin page ("Listinq bitir").
 */
return new class extends Migration
{
    public function up(): void
    {
        if ((float) config('services.listing.price_azn', 0) <= 0) {
            DB::table('teacher_profiles')->whereNotNull('listing_until')->update(['listing_until' => null]);
        }
    }

    public function down(): void
    {
        // The dates had no effect; nothing to restore.
    }
};
