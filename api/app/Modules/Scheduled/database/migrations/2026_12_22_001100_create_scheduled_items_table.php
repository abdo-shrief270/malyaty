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
        Schema::create('scheduled_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('kind', 20);
            $table->string('direction', 7);
            $table->string('title', 150);
            // For each time, always in the currency of the account.
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->ulid('account_id');
            $table->foreignUlid('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->ulid('contact_id')->nullable();
            // The schedule: `starts_on` is its first day, and it is replaced as a whole. The day of the month is that of
            // `starts_on`, or the last one of a shorter month.
            $table->string('frequency', 10);
            $table->smallInteger('interval')->default(1);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->smallInteger('total_occurrences')->nullable();
            // Every day of the schedule up to and with this one has its occurrence.
            $table->date('generated_until');
            // The first open occurrence. Null when there is none; `next_sort` is for sorting, where a null cannot stand.
            $table->date('next_on')->nullable();
            $table->date('next_sort')->storedAs("coalesce(next_on, date '9999-12-31')");
            $table->string('posting_mode', 10)->default('confirm');
            $table->string('status', 10)->default('active');
            $table->date('paused_on')->nullable();
            // Always those of the account, as for a transaction.
            $table->string('visibility', 16)->default('workspace');
            $table->foreignUlid('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->foreign(['account_id', 'workspace_id', 'currency'])->references(['id', 'workspace_id', 'currency'])->on('accounts');
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            $table->unique(['id', 'workspace_id']);
            $table->index(['workspace_id', 'next_sort', 'id']);
            $table->index('account_id');
            $table->index('contact_id');
            $table->index('category_id');
        });

        TenantTable::enum('scheduled_items', 'kind', ['salary', 'recurring_income', 'recurring_expense', 'subscription', 'variable_bill']);
        TenantTable::enum('scheduled_items', 'direction', ['inflow', 'outflow']);
        TenantTable::enum('scheduled_items', 'frequency', ['weekly', 'monthly', 'quarterly', 'yearly', 'custom']);
        TenantTable::enum('scheduled_items', 'posting_mode', ['auto', 'confirm']);
        TenantTable::enum('scheduled_items', 'status', ['active', 'paused', 'completed']);
        TenantTable::enum('scheduled_items', 'visibility', ['workspace', 'private']);
        foreach ([
            'amount_check' => 'amount > 0',
            'kind_direction_check' => "(direction = 'inflow') = (kind in ('salary', 'recurring_income'))",
            'schedule_check' => 'interval > 0 and (ends_on is null or total_occurrences is null) and (ends_on is null or ends_on >= starts_on) and (total_occurrences is null or total_occurrences > 0)',
            'estimate_check' => "kind <> 'variable_bill' or posting_mode = 'confirm'",
            'paused_check' => "(status = 'paused') = (paused_on is not null)",
            'owner_check' => "(visibility = 'private') = (owner_user_id is not null)",
        ] as $name => $rule) {
            DB::statement("alter table scheduled_items add constraint scheduled_items_{$name} check ({$rule})");
        }
        TenantTable::secure('scheduled_items');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_items');
    }
};
