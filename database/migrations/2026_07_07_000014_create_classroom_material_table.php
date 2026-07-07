<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A material shared to a class: every student of that class can read
        // it (the class-facing counterpart of the qurum library).
        Schema::create('classroom_material', function (Blueprint $table) {
            $table->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->cascadeOnDelete();
            $table->primary(['classroom_id', 'material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('classroom_material');
    }
};
