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
        Schema::create('attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // The alias a module registered in Support\AttachableTypes, never a class name.
            $table->string('attachable_type', 50);
            $table->ulid('attachable_id');
            $table->string('kind', 16);
            $table->string('disk', 50);
            $table->string('path')->unique();
            $table->string('original_name');
            $table->string('mime', 100);
            $table->bigInteger('size');
            $table->date('expires_on')->nullable();
            // The `expires_on` the reminder was raised for: another date gets a reminder of its own.
            $table->date('reminded_for')->nullable();
            $table->foreignUlid('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['workspace_id', 'attachable_type', 'attachable_id']);
        });

        TenantTable::enum('attachments', 'kind', ['receipt', 'contract', 'warranty', 'invoice', 'statement', 'other']);
        DB::statement('alter table attachments add constraint attachments_size_check check (size > 0)');
        DB::statement('create index attachments_expires_on_index on attachments (workspace_id, expires_on) where expires_on is not null');
        TenantTable::secure('attachments');
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
