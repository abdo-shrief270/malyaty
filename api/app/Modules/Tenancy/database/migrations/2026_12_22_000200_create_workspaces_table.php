<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The tenant itself (docs/02-data-model.md §A). Not a tenant table: a user finds their workspaces through
        // workspace_members, which is.
        Schema::create('workspaces', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type', 16);
            $table->string('name');
            $table->foreignUlid('owner_id')->constrained('users')->restrictOnDelete();
            $table->char('base_currency', 3);
            $table->char('country', 2);
            $table->string('timezone', 64);
            $table->string('locale', 5);
            $table->string('budget_mode', 24)->default('none');
            $table->jsonb('settings')->default('{}');
            $table->timestampsTz();
            $table->softDeletesTz();
        });

        TenantTable::enum('workspaces', 'type', ['personal', 'business']);
        TenantTable::enum('workspaces', 'locale', ['ar', 'en']);
        TenantTable::enum('workspaces', 'budget_mode', ['none', 'category_limit', 'envelope', 'percentage']);
    }

    public function down(): void
    {
        Schema::dropIfExists('workspaces');
    }
};
