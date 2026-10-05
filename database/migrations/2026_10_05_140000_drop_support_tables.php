<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The in-house support chat is gone, replaced by a WhatsApp button on both
 * sites (2026-10-05). Its two conversations were dumped to the VM before
 * this ran (~/backups/support-chat-2026-10-05.sql.gz). down() recreates the
 * empty tables exactly as 2026_08_31_000002 made them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_threads');
    }

    public function down(): void
    {
        Schema::create('support_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('guest_token', 64)->nullable()->unique();
            $table->string('guest_email')->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();

            $table->unique('user_id');
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_thread_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->text('body');
            $table->timestamp('read_by_admin_at')->nullable();
            $table->timestamp('read_by_user_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }
};
