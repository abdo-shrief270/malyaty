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
        Schema::create('departments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('parent_id')->nullable()->index();
            $table->string('name', 150);
            $table->boolean('is_archived')->default(false);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            // The target of everything that belongs to one.
            $table->unique(['id', 'workspace_id']);
        });
        Schema::table('departments', fn (Blueprint $table) => $table->foreign(['parent_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('departments'));
        DB::statement('alter table departments add constraint departments_parent_check check (parent_id <> id)');
        TenantTable::secure('departments');
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
    }
};
