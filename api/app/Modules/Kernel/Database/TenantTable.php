<?php

namespace App\Modules\Kernel\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Migration helpers for tenant tables (docs/02-data-model.md, tables marked `T`).
 *
 *     Schema::create('accounts', function (Blueprint $table) {
 *         $table->ulid('id')->primary();
 *         TenantTable::workspaceColumn($table);
 *         ...
 *     });
 *     TenantTable::secure('accounts');
 */
final class TenantTable
{
    /** Adds the indexed `workspace_id` column with its foreign key to `workspaces`. */
    public static function workspaceColumn(Blueprint $table, bool $nullable = false): ForeignKeyDefinition
    {
        $column = $table->foreignUlid('workspace_id');
        if ($nullable) {
            $column->nullable();
        }
        $table->index('workspace_id');

        return $column->constrained('workspaces')->cascadeOnDelete();
    }

    /**
     * Turns on row-level security: a row is readable and writable only while `app.workspace_id` on the connection
     * equals its `workspace_id`. FORCE makes the policy apply to the table's owner too, which is the role the
     * application connects with. With `$allowGlobalRows`, rows without a workspace (feed rows, system roles) are
     * readable by every workspace but writable only with tenancy switched off.
     */
    public static function secure(string $table, bool $allowGlobalRows = false): void
    {
        $bypass = "current_setting('app.tenancy_bypass', true) = 'on'";
        $own = "workspace_id = nullif(current_setting('app.workspace_id', true), '')";
        $read = $allowGlobalRows ? "workspace_id is null or {$own}" : $own;

        DB::statement("alter table {$table} enable row level security");
        DB::statement("alter table {$table} force row level security");

        if (! $allowGlobalRows) {
            DB::statement("create policy workspace_isolation on {$table} using ({$own} or {$bypass}) with check ({$own} or {$bypass})");

            return;
        }

        // Rows without a workspace can be read by everybody, so reading and writing need policies of their own:
        // one policy for all commands would let a workspace update or delete the shared rows it can see.
        DB::statement("create policy workspace_isolation on {$table} for select using ({$read} or {$bypass})");
        DB::statement("create policy workspace_isolation_insert on {$table} for insert with check ({$own} or {$bypass})");
        DB::statement("create policy workspace_isolation_update on {$table} for update using ({$own} or {$bypass}) with check ({$own} or {$bypass})");
        DB::statement("create policy workspace_isolation_delete on {$table} for delete using ({$own} or {$bypass})");
    }

    public static function unsecure(string $table): void
    {
        foreach (['', '_insert', '_update', '_delete'] as $suffix) {
            DB::statement("drop policy if exists workspace_isolation{$suffix} on {$table}");
        }
        DB::statement("alter table {$table} no force row level security");
        DB::statement("alter table {$table} disable row level security");
    }

    /**
     * `enum(...)` columns are strings with a check constraint.
     *
     * @param  list<string>  $values
     */
    public static function enum(string $table, string $column, array $values): void
    {
        $list = implode(', ', array_map(fn (string $value) => DB::getPdo()->quote($value), $values));

        DB::statement("alter table {$table} add constraint {$table}_{$column}_check check ({$column} in ({$list}))");
    }
}
