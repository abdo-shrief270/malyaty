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
        Schema::create('transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('type', 10);
            // Whether the money came in or went out. The amount is always above zero, and the two sides of a transfer
            // have the same type.
            $table->string('direction', 3);
            $table->string('status', 10);
            $table->ulid('account_id');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->decimal('fx_rate', 18, 8);
            $table->bigInteger('base_amount');
            // The rate as a person typed it: one unit of `fx_typed_per` costs this much of the other currency. Null when
            // it was looked up. `fx_rate` is rounded and may be the other way round, so it cannot stand in for this.
            $table->decimal('fx_typed', 18, 8)->nullable();
            $table->char('fx_typed_per', 3)->nullable();
            $table->date('occurred_on');
            $table->string('description', 500)->nullable();
            $table->ulid('contact_id')->nullable();
            // The branches module adds the foreign key when it makes its table.
            $table->ulid('branch_id')->nullable();
            $table->ulid('transfer_group_id')->nullable();
            $table->ulid('scheduled_occurrence_id')->nullable();
            $table->ulid('expense_claim_id')->nullable();
            $table->string('source', 12)->default('manual');
            $table->string('source_ref', 255)->nullable();
            // Support\Fingerprint, for finding duplicates. Not unique: two coffees on one day are two coffees.
            $table->char('fingerprint', 64)->nullable();
            // Always those of the account (Support\AccountVisibility). Reads rely on these two, never on the account's.
            $table->string('visibility', 16)->default('workspace');
            $table->foreignUlid('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Null when the app recorded it for nobody in particular: only `transactions.manage` changes it then.
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->jsonb('meta')->default('{}');
            // The description and the notes of the lines, folded by the application as contacts are.
            $table->text('search_key')->default('');
            $table->timestampsTz();
            $table->softDeletesTz();

            // The row is in the workspace and the currency of its account, whatever the application does.
            $table->foreign(['account_id', 'workspace_id', 'currency'])->references(['id', 'workspace_id', 'currency'])->on('accounts');
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            // The target of foreign keys that keep a row and its transaction in one workspace.
            $table->unique(['id', 'workspace_id']);
            // One side of each direction in a transfer.
            $table->unique(['transfer_group_id', 'direction']);
            // The list, and the list of one account.
            $table->index(['workspace_id', 'occurred_on', 'id']);
            $table->index(['account_id', 'occurred_on', 'id']);
            // The nightly check.
            $table->index(['workspace_id', 'account_id', 'status']);
            $table->index(['contact_id', 'occurred_on']);
            $table->index(['workspace_id', 'fingerprint']);
        });

        TenantTable::enum('transactions', 'type', ['income', 'expense', 'transfer']);
        TenantTable::enum('transactions', 'direction', ['in', 'out']);
        TenantTable::enum('transactions', 'status', ['draft', 'pending', 'posted', 'void']);
        TenantTable::enum('transactions', 'source', ['manual', 'template', 'scheduled', 'import', 'webhook', 'ai_receipt', 'ai_text', 'ai_voice', 'api']);
        TenantTable::enum('transactions', 'visibility', ['workspace', 'private']);
        foreach ([
            'amounts_check' => 'amount > 0 and base_amount >= 0 and fx_rate > 0',
            'type_direction_check' => "case type when 'income' then direction = 'in' when 'expense' then direction = 'out' else true end",
            'transfer_check' => "(type = 'transfer') = (transfer_group_id is not null)",
            'fx_typed_check' => '(fx_typed is null) = (fx_typed_per is null) and fx_typed > 0',
            'owner_check' => "(visibility = 'private') = (owner_user_id is not null)",
            'void_check' => "(status = 'void') = (voided_at is not null) and (status = 'void') = (void_reason is not null)",
            // What was posted or refused is history. Only a draft goes.
            'deleted_check' => "deleted_at is null or status = 'draft'",
        ] as $name => $rule) {
            DB::statement("alter table transactions add constraint transactions_{$name} check ({$rule})");
        }
        // For the modules that find their own rows again.
        DB::statement('create index transactions_source_ref_index on transactions (workspace_id, source, source_ref) where source_ref is not null');
        TenantTable::secure('transactions');
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
