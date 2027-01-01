<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_feeds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->index()->constrained('users')->cascadeOnDelete();
            // Goes with the membership. Somebody who leaves and comes back makes a new one.
            $table->foreignUlid('member_id')->index()->constrained('workspace_members')->cascadeOnDelete();
            $table->string('name', 100);
            $table->jsonb('include');
            $table->boolean('shows_amounts')->default(false);
            // sha256. The token itself is shown once and kept nowhere.
            $table->char('token_hash', 64)->unique();
            $table->timestampsTz();
            $table->index(['workspace_id', 'user_id', 'id']);
        });
        TenantTable::secure('calendar_feeds');
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_feeds');
    }
};
