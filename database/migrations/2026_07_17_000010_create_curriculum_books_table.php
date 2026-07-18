<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('curriculum_books', function (Blueprint $table) {
            $table->id();
            $table->string('source_id')->unique(); // e-derslik book id
            $table->string('curriculum')->default('Azerbaijani national curriculum');
            $table->string('subject_key'); // canonical: math|physics|chemistry|biology|informatics|…
            $table->unsignedTinyInteger('grade');
            $table->string('title');
            $table->string('authors')->nullable();
            $table->string('publisher')->nullable();
            $table->string('isbn')->nullable();
            $table->text('description')->nullable();
            $table->json('topics')->nullable(); // ordered table-of-contents list
            $table->timestamp('ingested_at')->nullable();
            $table->timestamps();

            // One official book per (curriculum, subject, grade) is the common lookup.
            $table->index(['curriculum', 'subject_key', 'grade']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('curriculum_books');
    }
};
