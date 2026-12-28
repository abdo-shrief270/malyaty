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
        Schema::create('transaction_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('transaction_id');
            // The place among the lines of the transaction, in the order they were sent.
            $table->unsignedSmallInteger('position')->default(0);
            // A category in use cannot be deleted.
            $table->foreignUlid('category_id')->nullable()->constrained('categories');
            // Both add up to those of the transaction, which also has the currency.
            $table->bigInteger('amount');
            $table->bigInteger('base_amount');
            // Their modules add the foreign keys and the indexes when they make their tables.
            $table->ulid('project_id')->nullable();
            $table->ulid('department_id')->nullable();
            $table->ulid('cost_center_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestampsTz();
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions')->cascadeOnDelete();
            $table->index(['transaction_id', 'position']);
            // Both columns, so that the filter by category is quick in every plan: right after a large import the statistics
            // are old, and with the category alone each transaction would read all lines of the category.
            $table->index(['category_id', 'transaction_id']);
        });

        DB::statement('alter table transaction_lines add constraint transaction_lines_amounts_check check (amount > 0 and base_amount >= 0)');
        TenantTable::secure('transaction_lines');
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_lines');
    }
};
