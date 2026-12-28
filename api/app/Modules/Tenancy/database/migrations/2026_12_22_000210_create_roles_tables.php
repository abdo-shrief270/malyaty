<?php

use App\Modules\Kernel\Database\TenantTable;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Null for the four system roles, which every workspace shares.
            TenantTable::workspaceColumn($table, nullable: true);
            $table->string('key', 64);
            $table->string('name', 100);
            $table->boolean('is_system')->default(false);
            $table->timestampsTz();
            $table->unique(['workspace_id', 'key']);
        });
        DB::statement('create unique index roles_system_key_unique on roles (key) where workspace_id is null');
        TenantTable::secure('roles', allowGlobalRows: true);

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('permission', 100);
            $table->timestampsTz();
            $table->unique(['role_id', 'permission']);
        });

        // No workspace_id of its own: a row is as readable as its role (the policies of `roles` apply inside the
        // subquery), and writable only for a role of the bound workspace.
        $visibleRole = 'exists (select 1 from roles where roles.id = role_permissions.role_id)';
        $ownRole = 'exists (select 1 from roles where roles.id = role_permissions.role_id and '
            ."(roles.workspace_id = nullif(current_setting('app.workspace_id', true), '') or current_setting('app.tenancy_bypass', true) = 'on'))";
        DB::statement('alter table role_permissions enable row level security');
        DB::statement('alter table role_permissions force row level security');
        DB::statement("create policy workspace_isolation on role_permissions for select using ({$visibleRole})");
        DB::statement("create policy workspace_isolation_insert on role_permissions for insert with check ({$ownRole})");
        DB::statement("create policy workspace_isolation_update on role_permissions for update using ({$ownRole}) with check ({$ownRole})");
        DB::statement("create policy workspace_isolation_delete on role_permissions for delete using ({$ownRole})");

        // The system roles hold no rows in role_permissions: what they may do follows from the modules that exist
        // (Support\PermissionResolver), so a new module needs no data change.
        app(WorkspaceContext::class)->withoutTenancy(function (): void {
            foreach (Role::SYSTEM as $key) {
                DB::table('roles')->insert([
                    'id' => Str::lower((string) Str::ulid()),
                    'workspace_id' => null,
                    'key' => $key,
                    'name' => Str::ucfirst($key),
                    'is_system' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
    }
};
