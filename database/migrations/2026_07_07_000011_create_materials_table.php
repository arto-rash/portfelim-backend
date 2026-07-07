<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Set = shared to that qurum's library; null = private.
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('kind'); // lesson_plan | worksheet | notes
            $table->string('language')->default('English');
            $table->text('instructions')->nullable();
            $table->longText('content')->nullable(); // markdown
            $table->string('status')->default('processing'); // processing | completed | failed
            $table->unsignedInteger('credits_spent')->default(0);
            $table->string('model_used')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('material_document', function (Blueprint $table) {
            $table->foreignId('material_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->primary(['material_id', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_document');
        Schema::dropIfExists('materials');
    }
};
