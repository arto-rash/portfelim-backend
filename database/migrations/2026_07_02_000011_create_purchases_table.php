<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Unified revenue log: credit-pack purchases and premium subscriptions.
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind'); // credits | premium
            $table->string('reference')->nullable(); // pack id or 'premium-30d'
            $table->unsignedInteger('credits')->nullable(); // credits granted (credit packs)
            $table->decimal('amount_azn', 8, 2);
            $table->string('description')->nullable();
            $table->timestamps();
            $table->index('created_at');
            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchases');
    }
};
