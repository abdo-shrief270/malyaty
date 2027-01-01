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
        // From which month on which mode holds. `workspaces.budget_mode` is the mode of the last row.
        Schema::create('budget_mode_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('mode', 20);
            $table->date('starts_on');
            $table->timestampsTz();
            $table->unique(['workspace_id', 'starts_on']);
        });
        TenantTable::enum('budget_mode_changes', 'mode', ['none', 'category_limit', 'envelope', 'percentage']);
        self::firstOfMonth('budget_mode_changes', 'starts_on');
        TenantTable::secure('budget_mode_changes');

        Schema::create('budgets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('scope_type', 20);
            // A category, project or cost center. The last ones have no table yet, so there is no foreign key: the module of the
            // scope is asked and holds the row while a budget is made (Support\BudgetBook), and CategoryUsage keeps the category.
            $table->ulid('scope_id')->nullable();
            $table->string('scope_key', 10)->nullable();
            $table->string('period', 10)->default('monthly');
            $table->char('currency', 3)->nullable();
            // Of the income, for a budget group. The others have rows in `budget_amounts`.
            $table->smallInteger('percent')->nullable();
            $table->boolean('rollover')->default(false);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->jsonb('alert_thresholds')->default('[80, 100]');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['id', 'workspace_id']);
            $table->index(['workspace_id', 'scope_type', 'scope_id']);
            $table->unique(['workspace_id', 'scope_key', 'starts_on']);
        });
        TenantTable::enum('budgets', 'scope_type', ['category', 'budget_group', 'project', 'cost_center']);
        TenantTable::enum('budgets', 'scope_key', ['needs', 'wants', 'savings']);
        TenantTable::enum('budgets', 'period', ['monthly', 'total']);
        DB::statement(<<<'SQL'
            alter table budgets add constraint budgets_scope_check check (case scope_type
                when 'budget_group' then scope_key is not null and scope_id is null and percent between 0 and 100 and period = 'monthly' and not rollover
                else scope_key is null and scope_id is not null and percent is null and currency is not null end)
            SQL);
        DB::statement(<<<'SQL'
            alter table budgets add constraint budgets_time_check check (case period
                when 'total' then scope_type in ('project', 'cost_center') and ends_on is not null and not rollover
                else extract(day from starts_on) = 1 end)
            SQL);
        DB::statement('alter table budgets add constraint budgets_days_check check (ends_on >= starts_on)');
        // One that goes on for each scope. That a `total` one does not meet another is checked with the turn taken.
        DB::statement('create unique index budgets_running_unique on budgets (workspace_id, scope_type, scope_id) where ends_on is null and scope_id is not null');
        TenantTable::secure('budgets');

        Schema::create('budget_amounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('budget_id');
            $table->date('starts_on');
            // In the currency of the budget.
            $table->bigInteger('amount');
            $table->timestampsTz();
            $table->foreign(['budget_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('budgets')->cascadeOnDelete();
            $table->unique(['budget_id', 'starts_on']);
        });
        DB::statement('alter table budget_amounts add constraint budget_amounts_amount_check check (amount > 0)');
        self::firstOfMonth('budget_amounts', 'starts_on');
        TenantTable::secure('budget_amounts');

        // What was put in the envelope of a category in a month, in the base currency.
        Schema::create('envelope_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->date('month_on');
            $table->foreignUlid('category_id')->index()->constrained('categories');
            $table->bigInteger('allocated_amount');
            $table->boolean('rollover')->default(false);
            $table->timestampsTz();
            $table->unique(['workspace_id', 'month_on', 'category_id']);
        });
        DB::statement('alter table envelope_allocations add constraint envelope_allocations_amount_check check (allocated_amount >= 0)');
        self::firstOfMonth('envelope_allocations', 'month_on');
        TenantTable::secure('envelope_allocations');

        // The events that were raised, so that none is raised twice.
        Schema::create('budget_alerts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('subject_type', 20);
            // The id of the budget, that of the category of an envelope, or the key of the group.
            $table->string('subject_key', 26);
            // Null for a budget that is one amount for all its days.
            $table->date('month_on')->nullable();
            $table->smallInteger('threshold');
            // Whose own spending got it there. Null when shared spending did, which is for everybody.
            $table->foreignUlid('for_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->timestampsTz();
        });
        TenantTable::enum('budget_alerts', 'subject_type', ['budget', 'envelope', 'budget_group']);
        DB::statement('create unique index budget_alerts_once_unique on budget_alerts (workspace_id, subject_type, subject_key, month_on, threshold, for_user_id) nulls not distinct');
        TenantTable::secure('budget_alerts');
    }

    public function down(): void
    {
        foreach (['budget_alerts', 'envelope_allocations', 'budget_amounts', 'budgets', 'budget_mode_changes'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private static function firstOfMonth(string $table, string $column): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$column}_check check (extract(day from {$column}) = 1)");
    }
};
