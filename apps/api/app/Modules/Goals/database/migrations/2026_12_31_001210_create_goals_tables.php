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
        Schema::create('savings_goals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('name', 150);
            $table->bigInteger('target_amount');
            $table->char('currency', 3);
            $table->date('target_on')->nullable();
            // Only says where the money is kept.
            $table->foreignUlid('account_id')->nullable()->index()->constrained('accounts');
            $table->string('status', 10)->default('active');
            // The order of the list, which has to be columns without null: active ones first, the nearest day first.
            $table->string('sort_key', 12)->storedAs("case status when 'active' then '1' when 'reached' then '2' else '3' end || coalesce(lpad((target_on - date '1900-01-01')::text, 8, '0'), '99999999')");
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('savings_goals', 'status', ['active', 'reached', 'archived']);
        DB::statement('alter table savings_goals add constraint savings_goals_target_check check (target_amount > 0)');
        TenantTable::secure('savings_goals');

        Schema::create('goal_contributions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('goal_id');
            $table->ulid('transaction_id')->nullable()->index();
            // In the currency of the goal.
            $table->bigInteger('amount');
            $table->date('contributed_on');
            $table->string('note', 200)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign(['goal_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('savings_goals');
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            $table->index(['goal_id', 'contributed_on', 'id']);
            $table->index(['workspace_id', 'contributed_on']);
        });
        DB::statement('alter table goal_contributions add constraint goal_contributions_amount_check check (amount > 0)');
        TenantTable::secure('goal_contributions');
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_contributions');
        Schema::dropIfExists('savings_goals');
    }
};
