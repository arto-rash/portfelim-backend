<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('title')->nullable()->after('user_id');
            $table->string('kind')->default('file')->after('title');   // file | url
            $table->string('source_url')->nullable()->after('kind');
            $table->longText('extracted_text')->nullable()->after('size');
            $table->boolean('is_global')->default(false)->after('extracted_text');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['title', 'kind', 'source_url', 'extracted_text', 'is_global']);
        });
    }
};
