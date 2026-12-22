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
        Schema::create('categories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('parent_id')->nullable()->index();
            $table->string('kind', 10);
            $table->string('name', 100);
            $table->string('icon', 50)->nullable();
            $table->char('color', 7)->nullable();
            $table->string('budget_group', 10)->nullable();
            // Set on the categories the app itself records in (Support\SystemCategories).
            $table->string('system_key', 50)->nullable();
            // Which default category it started as (Support\DefaultCategories). It survives a new name, so suggestions
            // such as "fuel is used often" (docs/04-modules-and-onboarding.md §2) can still find it.
            $table->string('default_key', 50)->nullable();
            $table->boolean('is_archived')->default(false);
            // Position among the children of one parent, or among the parents of one kind.
            $table->unsignedInteger('sort')->default(0);
            // Null for the categories the app made: only members with `categories.manage` change those.
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'system_key']);
            $table->unique(['id', 'workspace_id', 'kind']);
        });

        Schema::table('categories', function (Blueprint $table) {
            // The parent is in the same workspace and of the same kind, whatever the application does.
            $table->foreign(['parent_id', 'workspace_id', 'kind'])->references(['id', 'workspace_id', 'kind'])->on('categories');
        });

        TenantTable::enum('categories', 'kind', ['income', 'expense']);
        TenantTable::enum('categories', 'budget_group', ['needs', 'wants', 'savings']);
        DB::statement("alter table categories add constraint categories_budget_group_kind_check check (budget_group is null or kind = 'expense')");
        DB::statement('alter table categories add constraint categories_system_not_archived_check check (system_key is null or not is_archived)');
        DB::statement('alter table categories add constraint categories_not_own_parent_check check (parent_id <> id)');
        TenantTable::secure('categories');

        // The workspaces that had their chance at the default categories (Actions\SeedDefaultCategories).
        Schema::create('category_seeds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->timestampsTz();
            $table->unique('workspace_id');
        });
        TenantTable::secure('category_seeds');
    }

    public function down(): void
    {
        Schema::dropIfExists('category_seeds');
        Schema::dropIfExists('categories');
    }
};
