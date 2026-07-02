<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_profiles', function (Blueprint $table) {
            // Paid placement: profile ranks first in the directory until this.
            $table->timestamp('premium_until')->nullable()->after('is_public');
            $table->index('premium_until');
        });
    }

    public function down(): void
    {
        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dropIndex(['premium_until']);
            $table->dropColumn('premium_until');
        });
    }
};
