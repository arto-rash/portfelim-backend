<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reusable library resources link to many sets (and a set uses many resources).
        Schema::create('question_set_document', function (Blueprint $table) {
            $table->foreignId('question_set_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->primary(['question_set_id', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_set_document');
    }
};
