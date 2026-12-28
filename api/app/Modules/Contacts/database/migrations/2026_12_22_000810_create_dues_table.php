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
        Schema::create('dues', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('contact_id');
            $table->string('direction', 10);
            $table->string('kind', 20);
            $table->string('title', 150);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->bigInteger('settled_amount')->default(0);
            $table->date('due_on')->nullable();
            // For sorting: a cursor cannot stand on a null. Dues without a date come last.
            $table->date('due_sort')->storedAs("coalesce(due_on, date '9999-12-31')");
            $table->string('status', 10)->default('open');
            // The record of another module that made it, by its morph map alias.
            $table->string('origin_type', 50)->nullable();
            $table->ulid('origin_id')->nullable();
            // The projects module adds the foreign key when it makes its table.
            $table->ulid('project_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            // The due and its contact are in the same workspace, whatever the application does.
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            // The target of `due_payments` and other tables that point at a due.
            $table->unique(['id', 'workspace_id']);
            $table->index(['contact_id', 'status']);
            $table->index(['workspace_id', 'due_sort', 'id']);
            $table->index(['origin_type', 'origin_id']);
        });

        TenantTable::enum('dues', 'direction', ['receivable', 'payable']);
        TenantTable::enum('dues', 'kind', ['loan', 'shared_expense', 'milestone', 'invoice', 'vendor_bill', 'expense_claim', 'other']);
        DB::statement('alter table dues add constraint dues_amount_check check (amount > 0)');
        DB::statement('alter table dues add constraint dues_origin_check check ((origin_type is null) = (origin_id is null))');
        // The status always follows from the two amounts; `cancelled` is possible only while nothing is settled.
        DB::statement(<<<'SQL'
            alter table dues add constraint dues_status_check check (case status
                when 'open' then settled_amount = 0
                when 'cancelled' then settled_amount = 0
                when 'partial' then settled_amount > 0 and settled_amount < amount
                when 'settled' then settled_amount = amount
                else false end)
            SQL);
        TenantTable::secure('dues');
    }

    public function down(): void
    {
        Schema::dropIfExists('dues');
    }
};
