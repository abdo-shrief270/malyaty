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
        Schema::create('cost_centers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('type', 10);
            $table->string('name', 150);
            $table->string('plate', 30)->nullable();
            $table->string('model', 100)->nullable();
            $table->boolean('is_archived')->default(false);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            // The target of everything that belongs to one.
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('cost_centers', 'type', ['vehicle', 'property', 'equipment', 'general']);
        TenantTable::secure('cost_centers');

        Schema::create('asset_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('cost_center_id');
            $table->date('logged_on');
            $table->integer('odometer')->nullable();
            $table->decimal('fuel_liters', 8, 2)->nullable();
            $table->boolean('is_full_tank')->default(false);
            // Stays when the expense is cancelled: whoever reads it looks at the transaction. One expense, one log.
            $table->ulid('transaction_id')->nullable()->unique();
            $table->string('note', 200)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign(['cost_center_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('cost_centers');
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions');
            $table->index(['cost_center_id', 'logged_on', 'id']);
        });
        DB::statement('alter table asset_logs add constraint asset_logs_says_something_check check (odometer is not null or fuel_liters is not null)');
        DB::statement('alter table asset_logs add constraint asset_logs_values_check check (odometer >= 0 and fuel_liters > 0)');
        DB::statement('alter table asset_logs add constraint asset_logs_full_tank_check check (fuel_liters is not null or not is_full_tank)');
        TenantTable::secure('asset_logs');

        Schema::create('asset_reminders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('cost_center_id')->index();
            $table->string('title', 150);
            $table->date('due_on')->nullable();
            $table->integer('due_odometer')->nullable();
            $table->smallInteger('repeat_months')->nullable();
            $table->integer('repeat_distance')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->char('currency', 3)->nullable();
            $table->ulid('scheduled_item_id')->nullable()->index();
            $table->string('status', 10)->default('active');
            $table->date('last_done_on')->nullable();
            $table->integer('last_done_odometer')->nullable();
            $table->date('snoozed_until')->nullable();
            // Since it became due, or due again after it was put off.
            $table->timestampTz('announced_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->foreign(['cost_center_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('cost_centers');
            $table->foreign(['scheduled_item_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('scheduled_items');
        });
        TenantTable::enum('asset_reminders', 'status', ['active', 'done']);
        DB::statement('alter table asset_reminders add constraint asset_reminders_due_check check (due_on is not null or due_odometer is not null)');
        DB::statement(<<<'SQL'
            alter table asset_reminders add constraint asset_reminders_repeat_check
                check ((repeat_months is null or (repeat_months > 0 and due_on is not null)) and (repeat_distance is null or (repeat_distance > 0 and due_odometer is not null)))
            SQL);
        DB::statement('alter table asset_reminders add constraint asset_reminders_amount_check check ((amount is null) = (currency is null) and (amount is null or amount > 0))');
        TenantTable::secure('asset_reminders');
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_reminders');
        Schema::dropIfExists('asset_logs');
        Schema::dropIfExists('cost_centers');
    }
};
