<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Everything a super-admin changes: who, what, the subject, a summary of the change, from where and when. A global
// table, not tenant data. Rows are never updated.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_log', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Null for a change made from the console (artisan).
            $table->foreignUlid('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100);
            $table->string('subject_type', 100)->nullable();
            $table->string('subject_id', 64)->nullable();
            // What the subject was called at the time, so the entry still reads after the subject is gone.
            $table->string('subject_label')->nullable();
            $table->jsonb('changes')->default('{}');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('created_at');
            $table->index(['subject_type', 'subject_id']);
            $table->index('admin_id');
            $table->index('action');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_log');
    }
};
