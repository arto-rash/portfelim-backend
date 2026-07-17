<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            // Per-question assessment metadata: {bloom, difficulty, standard,
            // skill, minutes, accept?: string[], why_wrong?: string[]}
            $table->json('meta')->nullable()->after('explanation');
            // PISA-style shared reading passage; consecutive questions carrying
            // the identical passage text render it once as a group.
            $table->text('passage')->nullable()->after('prompt');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn(['meta', 'passage']);
        });
    }
};
