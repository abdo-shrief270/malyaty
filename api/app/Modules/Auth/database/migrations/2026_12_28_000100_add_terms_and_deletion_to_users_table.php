<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Which version of the terms and the privacy policy the user agreed to when they registered, and when.
            $table->string('terms_version', 32)->nullable();
            $table->timestampTz('terms_accepted_at')->nullable();
            // Set when the user deleted their account: from then on the row may be emptied for good. A suspended user is
            // soft-deleted too and has none, so nothing of theirs is ever removed by itself.
            $table->timestampTz('purge_after')->nullable()->index();
            // When that happened. The row stays without a person in it, for the records in the workspaces of others.
            $table->timestampTz('purged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['terms_version', 'terms_accepted_at', 'purge_after', 'purged_at']);
        });
    }
};
