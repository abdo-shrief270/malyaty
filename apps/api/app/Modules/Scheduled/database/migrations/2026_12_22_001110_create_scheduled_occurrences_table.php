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
        Schema::create('scheduled_occurrences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('scheduled_item_id');
            $table->date('due_on');
            // What was planned. What really moved is in the transaction.
            $table->bigInteger('amount');
            $table->char('currency', 3);
            // Whether an open one is upcoming, due or overdue follows from the day and is not stored.
            $table->string('status', 10)->default('open');
            // Posted when the occurrence is, else pending. A void one lets go of it.
            $table->ulid('transaction_id')->nullable()->unique();
            // Recorded or skipped while the item was private, which it no longer is: theirs alone.
            $table->foreignUlid('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Nothing is recorded by itself any more: somebody took it back or opened it again, or its day is long past.
            $table->boolean('needs_person')->default(false);
            // Why it could not be recorded, and the last day that was tried.
            $table->string('problem', 40)->nullable();
            $table->date('tried_on')->nullable();
            $table->timestampTz('announced_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['scheduled_item_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('scheduled_items')->cascadeOnDelete();
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            $table->unique(['scheduled_item_id', 'due_on']);
            $table->index(['workspace_id', 'due_on', 'status']);
        });

        TenantTable::enum('scheduled_occurrences', 'status', ['open', 'posted', 'skipped']);
        DB::statement('alter table scheduled_occurrences add constraint scheduled_occurrences_amount_check check (amount > 0)');
        DB::statement("alter table scheduled_occurrences add constraint scheduled_occurrences_transaction_check check (case status when 'posted' then transaction_id is not null when 'skipped' then transaction_id is null else true end)");
        TenantTable::secure('scheduled_occurrences');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_occurrences');
    }
};
