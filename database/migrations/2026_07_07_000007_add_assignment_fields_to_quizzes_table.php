<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Column defaults ARE the back-compat story: every pre-existing quiz
        // row keeps behaving exactly as before (public link share, password
        // required, always-open, results visible).
        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreignId('classroom_id')
                ->nullable()
                ->after('group_id')
                ->constrained()
                ->nullOnDelete();
            $table->string('kind')->default('exam')->after('classroom_id'); // exam | homework
            $table->timestamp('opens_at')->nullable()->after('is_open');
            $table->boolean('password_required')->default(true)->after('code');
            $table->boolean('show_results')->default(true)->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('classroom_id');
            $table->dropColumn(['kind', 'opens_at', 'password_required', 'show_results']);
        });
    }
};
