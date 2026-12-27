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
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // Who may see it is a matter of the account alone, so nothing here says so a second time.
            $table->ulid('account_id');
            $table->date('statement_on');
            $table->char('currency', 3);
            $table->bigInteger('statement_balance_amount');
            $table->bigInteger('app_balance_amount');
            $table->bigInteger('difference_amount');
            $table->string('note', 500)->nullable();
            $table->ulid('adjustment_transaction_id')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            // The row is in the workspace and the currency of its account, whatever the application does.
            $table->foreign(['account_id', 'workspace_id', 'currency'])->references(['id', 'workspace_id', 'currency'])->on('accounts');
            $table->foreign(['adjustment_transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            $table->unique('adjustment_transaction_id');
            // The history of an account.
            $table->index(['account_id', 'id']);
        });

        DB::statement('alter table reconciliations add constraint reconciliations_difference_check check (difference_amount = statement_balance_amount - app_balance_amount)');
        DB::statement('alter table reconciliations add constraint reconciliations_adjustment_check check (difference_amount <> 0 or adjustment_transaction_id is null)');
        TenantTable::secure('reconciliations');
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliations');
    }
};
