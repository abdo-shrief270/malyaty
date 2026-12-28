<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Written by the Kernel's ActivityLogger from every mutating Action. Rows are never updated.
        Schema::create('activity_log', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Set when a super-admin did it while acting as the user (Admin module): who, and in which impersonation.
            // The second is no foreign key, because the table of a later module holds it.
            $table->foreignUlid('impersonated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->ulid('impersonation_id')->nullable()->index();
            $table->string('action', 100);
            $table->string('subject_type', 100);
            $table->string('subject_id', 64);
            $table->jsonb('changes')->default('{}');
            // Set when the subject is somebody's private row: only that user reads the entry (CLAUDE.md rule 2).
            $table->ulid('private_to')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('created_at');
            $table->index(['workspace_id', 'subject_type', 'subject_id']);
            $table->index(['workspace_id', 'user_id']);
        });

        TenantTable::secure('activity_log');
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
