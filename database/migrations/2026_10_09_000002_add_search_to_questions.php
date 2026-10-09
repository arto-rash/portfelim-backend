<?php

use App\Support\SearchText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The question bank searches every question a teacher has made. "search"
 * holds its text folded (App\Support\SearchText), kept up to date on save
 * (Question::booted); filled here for the questions already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->text('search')->nullable();
        });

        DB::table('questions')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('questions')->where('id', $row->id)->update([
                    'search' => SearchText::forQuestion($row->prompt, json_decode((string) $row->options, true), $row->answer),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn('search');
        });
    }
};
