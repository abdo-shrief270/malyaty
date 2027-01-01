<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Reports that members asked for as files. Each is its member's alone and lasts for a day.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('report', 30);
            $table->jsonb('params');
            $table->string('format', 4);
            $table->string('locale', 2);
            $table->string('name', 150);
            $table->string('status', 6);
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->bigInteger('size')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'created_at']);
            $table->index('user_id');
        });
        TenantTable::enum('exports', 'format', ['pdf', 'xlsx', 'csv']);
        TenantTable::enum('exports', 'status', ['queued', 'ready', 'failed']);
        TenantTable::secure('exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
    }
};
