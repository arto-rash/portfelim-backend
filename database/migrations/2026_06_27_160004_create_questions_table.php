<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_set_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // mcq | open
            $table->unsignedInteger('position')->default(0);
            $table->text('prompt');
            $table->json('options')->nullable(); // array of strings for mcq
            $table->text('answer')->nullable();  // correct option text (mcq) or model answer (open)
            $table->text('explanation')->nullable();
            $table->unsignedInteger('points')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};
