<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who the workspace is for (docs/04-modules-and-onboarding.md §4): it decides what a workspace starts with, never what
        // it may do.
        Schema::table('workspaces', fn (Blueprint $table) => $table->string('persona', 16)->default('essentials'));
        DB::table('workspaces')->where('type', 'business')->update(['persona' => 'business']);

        TenantTable::enum('workspaces', 'persona', ['essentials', 'freelancer', 'business']);
        DB::statement("alter table workspaces add constraint workspaces_persona_of_type_check check ((type = 'business') = (persona = 'business'))");
        // Every workspace names its own from here on.
        DB::statement('alter table workspaces alter column persona drop default');
    }

    public function down(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('persona'));
    }
};
