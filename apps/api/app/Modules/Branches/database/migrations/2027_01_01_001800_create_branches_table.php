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
        Schema::create('branches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('name', 150);
            $table->string('code', 20)->nullable();
            $table->boolean('is_archived')->default(false);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            // The target of everything that belongs to one.
            $table->unique(['id', 'workspace_id']);
        });
        DB::statement('create unique index branches_code_unique on branches (workspace_id, lower(code)) where deleted_at is null');
        TenantTable::secure('branches');
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
