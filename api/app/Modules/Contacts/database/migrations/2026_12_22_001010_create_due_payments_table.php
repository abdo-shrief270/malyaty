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
        Schema::create('due_payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('due_id');
            $table->ulid('transaction_id');
            // What it pays of the due. The currency is that of the due, kept here because a due whose payments are all void
            // can change its own.
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            // The three are in the same workspace, whatever the application does.
            $table->foreign(['due_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('dues');
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            // A transaction pays a due once. A second click would pay it twice.
            $table->unique(['due_id', 'transaction_id']);
            $table->index('transaction_id');
        });

        DB::statement('alter table due_payments add constraint due_payments_amount_check check (amount > 0)');
        TenantTable::secure('due_payments');
    }

    public function down(): void
    {
        Schema::dropIfExists('due_payments');
    }
};
