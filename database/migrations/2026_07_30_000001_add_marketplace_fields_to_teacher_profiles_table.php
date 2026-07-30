<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_profiles', function (Blueprint $table) {
            // Structured location, replacing the free-text `location` string
            // (dropped by the data migration that follows). District only ever
            // applies to Baku — see config/teaching.php.
            $table->string('city')->nullable()->after('bio');
            $table->string('district')->nullable()->after('city');

            // Contact channels. Only `phone` is required to publish; the rest
            // are optional. None of these are ever included in the public
            // profile payload — they are served exclusively by the throttled
            // reveal endpoint so the numbers stay out of crawled HTML.
            $table->string('phone')->nullable();
            $table->string('whatsapp')->nullable();
            $table->string('telegram')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('instagram')->nullable();
            $table->string('facebook')->nullable();
            $table->string('linkedin')->nullable();

            // Paid-listing seam. Free at launch (price 0), so this is granted
            // on publish; when a payment provider lands it becomes the gate.
            $table->timestamp('listing_until')->nullable();

            $table->index('city');
            $table->index('district');
            $table->index('listing_until');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dropIndex(['city']);
            $table->dropIndex(['district']);
            $table->dropIndex(['listing_until']);
            $table->dropColumn([
                'city', 'district', 'phone', 'whatsapp', 'telegram',
                'contact_email', 'instagram', 'facebook', 'linkedin',
                'listing_until',
            ]);
        });
    }
};
