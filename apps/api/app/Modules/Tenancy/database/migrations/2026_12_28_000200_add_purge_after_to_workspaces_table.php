<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            // Set when the owner closed the workspace: from then on it is removed for good, with everything in it. One that
            // support closed has none and waits.
            $table->timestampTz('purge_after')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('purge_after');
        });
    }
};
