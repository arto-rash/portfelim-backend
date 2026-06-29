<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            // Sets sharing a group_id are variants of one exam (Variant 1, 2, …).
            $table->uuid('group_id')->nullable()->index()->after('user_id');
            $table->unsignedInteger('variant_number')->default(1)->after('group_id');
        });
    }

    public function down(): void
    {
        Schema::table('question_sets', function (Blueprint $table) {
            $table->dropColumn(['group_id', 'variant_number']);
        });
    }
};
