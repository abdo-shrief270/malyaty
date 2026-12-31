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
        Schema::create('shared_expenses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // It has the total, the account, the day, and who may see it. One split for each.
            $table->ulid('transaction_id')->unique();
            $table->string('title', 150);
            $table->string('group_label', 60)->nullable();
            $table->string('split_method', 10);
            // Of the own part, also while that is zero and has no line in the transaction.
            $table->foreignUlid('category_id')->nullable()->index()->constrained('categories');
            // What the own line of the transaction says.
            $table->bigInteger('own_amount');
            $table->date('due_on')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('shared_expenses', 'split_method', ['equal', 'exact', 'percent']);
        DB::statement('alter table shared_expenses add constraint shared_expenses_own_amount_check check (own_amount >= 0)');
        TenantTable::secure('shared_expenses');

        Schema::create('shared_expense_shares', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('shared_expense_id');
            $table->unsignedSmallInteger('position');
            // Null for the own part.
            $table->ulid('contact_id')->nullable()->index();
            // In the currency of the transaction.
            $table->bigInteger('amount');
            // Hundredths of a percent, as somebody typed them.
            $table->unsignedSmallInteger('percent')->nullable();
            // What the contact owes.
            $table->ulid('due_id')->nullable()->unique();
            $table->timestampsTz();
            $table->foreign(['shared_expense_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('shared_expenses')->cascadeOnDelete();
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            $table->foreign(['due_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('dues');
        });
        // Each contact once, and one own part.
        DB::statement('alter table shared_expense_shares add constraint shared_expense_shares_contact_unique unique nulls not distinct (shared_expense_id, contact_id)');
        DB::statement(<<<'SQL'
            alter table shared_expense_shares add constraint shared_expense_shares_check
                check ((contact_id is null) = (due_id is null) and amount >= case when contact_id is null then 0 else 1 end and percent between 0 and 10000)
            SQL);
        TenantTable::secure('shared_expense_shares');
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_expense_shares');
        Schema::dropIfExists('shared_expenses');
    }
};
