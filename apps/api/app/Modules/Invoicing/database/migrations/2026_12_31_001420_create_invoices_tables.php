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
        Schema::create('invoice_settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // Null: the name of the workspace.
            $table->string('business_name', 100)->nullable();
            $table->string('tagline', 150)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('payment_details', 1000)->nullable();
            $table->string('default_notes', 1000)->nullable();
            $table->char('default_language', 2);
            $table->smallInteger('due_days')->default(14);
            $table->string('prefix', 20)->default('INV-');
            // Moved only under the lock of this row, by an invoice that is issued: so there are no gaps.
            $table->integer('next_number')->default(1);
            $table->smallInteger('digits')->default(4);
            $table->foreignUlid('logo_attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
            $table->timestampsTz();
            $table->unique('workspace_id');
        });
        TenantTable::enum('invoice_settings', 'default_language', ['ar', 'en']);
        DB::statement('alter table invoice_settings add constraint invoice_settings_numbers_check check (next_number > 0 and digits between 1 and 9 and due_days between 0 and 365)');
        TenantTable::secure('invoice_settings');

        Schema::create('invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('contact_id')->index();
            $table->ulid('project_id')->nullable()->index();
            $table->string('number', 32)->nullable();
            // The number as it is searched, Contacts' SearchText.
            $table->string('search_key', 100)->nullable();
            $table->string('status', 10)->default('draft');
            $table->char('currency', 3);
            $table->bigInteger('subtotal_amount');
            $table->bigInteger('discount_amount')->default(0);
            $table->bigInteger('total_amount');
            $table->date('issued_on')->nullable();
            $table->date('due_on')->nullable();
            $table->char('language', 2);
            $table->string('notes', 1000)->nullable();
            // Who sent it and who gets it, as they were when it was issued.
            $table->jsonb('sender')->nullable();
            $table->jsonb('client')->nullable();
            $table->ulid('due_id')->nullable()->index();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('last_sent_at')->nullable();
            $table->string('last_sent_to', 254)->nullable();
            $table->integer('sent_count')->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            $table->foreign(['project_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('projects');
            $table->foreign(['due_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('dues');
            $table->unique(['workspace_id', 'number']);
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('invoices', 'status', ['draft', 'sent', 'partial', 'paid', 'void']);
        TenantTable::enum('invoices', 'language', ['ar', 'en']);
        DB::statement('alter table invoices add constraint invoices_amounts_check check (discount_amount >= 0 and discount_amount <= subtotal_amount and total_amount = subtotal_amount - discount_amount)');
        DB::statement(<<<'SQL'
            alter table invoices add constraint invoices_issued_check check (case status
                when 'draft' then due_id is null and issued_at is null
                else num_nulls(number, issued_on, due_on, sender, client, due_id, issued_at) = 0 and total_amount > 0 end)
            SQL);
        TenantTable::secure('invoices');

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('invoice_id');
            $table->smallInteger('position');
            $table->string('description', 500);
            $table->decimal('quantity', 11, 2);
            // In the currency of the invoice.
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->timestampsTz();
            $table->foreign(['invoice_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('invoices')->cascadeOnDelete();
            $table->unique(['invoice_id', 'position']);
            $table->unique(['id', 'workspace_id']);
        });
        DB::statement('alter table invoice_items add constraint invoice_items_amounts_check check (quantity > 0 and unit_amount >= 0 and amount >= 0)');
        TenantTable::secure('invoice_items');

        // The work an item is for: one milestone, or time entries. Neither has a foreign key: a cancelled invoice keeps what it
        // was for also when that is deleted later, and time belongs to a module this one does not know.
        Schema::create('invoice_work', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('invoice_id')->index();
            $table->ulid('invoice_item_id')->index();
            $table->ulid('milestone_id')->nullable();
            $table->ulid('time_entry_id')->nullable();
            // When the invoice was cancelled. The work is free from then on.
            $table->timestampTz('released_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['invoice_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('invoices')->cascadeOnDelete();
            $table->foreign(['invoice_item_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('invoice_items')->cascadeOnDelete();
        });
        DB::statement('alter table invoice_work add constraint invoice_work_one_check check (num_nonnulls(milestone_id, time_entry_id) = 1)');
        foreach (['milestone_id', 'time_entry_id'] as $column) {
            // Nothing is on two invoices, drafts included.
            DB::statement("create unique index invoice_work_{$column}_unique on invoice_work ({$column}) where released_at is null and {$column} is not null");
        }
        TenantTable::secure('invoice_work');
    }

    public function down(): void
    {
        foreach (['invoice_work', 'invoice_items', 'invoices', 'invoice_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
