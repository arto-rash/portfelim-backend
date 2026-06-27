<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('language')->default('English');
            $table->text('instructions')->nullable();
            $table->unsignedInteger('num_mcq')->default(0);
            $table->unsignedInteger('num_open')->default(0);
            $table->string('status')->default('completed'); // processing | completed | failed
            $table->unsignedInteger('credits_spent')->default(0);
            $table->string('model_used')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_sets');
    }
};
