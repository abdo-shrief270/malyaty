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
        Schema::create('workspace_members', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // Null until an invitation is accepted.
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('role_id')->constrained('roles')->restrictOnDelete();
            $table->string('status', 16);
            $table->string('invited_email')->nullable();
            // The SHA-256 of the token in the invitation link. The token itself is only in the email.
            $table->char('invite_token', 64)->nullable()->unique();
            $table->timestampTz('invite_expires_at')->nullable();
            $table->foreignUlid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        TenantTable::enum('workspace_members', 'status', ['invited', 'active', 'suspended']);
        // One open invitation per address in a workspace.
        DB::statement("create unique index workspace_members_open_invite_unique on workspace_members (workspace_id, lower(invited_email)) where status = 'invited'");
        TenantTable::secure('workspace_members');
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_members');
    }
};
