<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A teacher's earlier profile links. The link is made from the name, so a
 * name change moves it; links already shared keep working through these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_profile_old_slugs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
            $table->string('slug')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_profile_old_slugs');
    }
};
