<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Membership lifecycle: pending (join request awaiting approval) ->
        // active -> suspended (admin can reactivate). Default 'active' keeps
        // every existing row (and direct admin adds) fully functional.
        Schema::table('organization_members', function (Blueprint $table) {
            $table->string('status')->default('active')->after('org_role')->index();
        });
    }

    public function down(): void
    {
        Schema::table('organization_members', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
