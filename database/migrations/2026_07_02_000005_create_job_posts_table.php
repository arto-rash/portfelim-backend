<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // hirer
            $table->string('title');
            $table->string('subject')->nullable();
            $table->text('description');
            $table->string('location')->nullable();
            $table->string('employment_type')->nullable(); // full_time|part_time|contract|tutoring
            $table->string('salary')->nullable(); // free text, e.g. "800-1200 AZN"
            $table->string('status')->default('open'); // open|closed
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_posts');
    }
};
