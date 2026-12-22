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
        Schema::create('accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('type', 16);
            $table->string('name', 100);
            $table->char('currency', 3);
            $table->bigInteger('opening_balance_amount')->default(0);
            $table->date('opening_on');
            // Moved only by Support\AccountBalances and by a new opening balance.
            $table->bigInteger('current_balance_amount')->default(0);
            $table->string('institution', 100)->nullable();
            // Never more of a card or account number than this.
            $table->char('last_four', 4)->nullable();
            $table->string('visibility', 16)->default('workspace');
            $table->foreignUlid('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // The member who holds the money of a custody.
            $table->foreignUlid('holder_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // For WP-207, which adds the foreign key and accepts it from clients.
            $table->ulid('branch_id')->nullable();
            $table->boolean('include_in_safe_to_spend');
            $table->boolean('is_archived')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->foreign('currency')->references('code')->on('currencies');
            // For foreign keys that keep a row in the workspace and the currency of its account. It also makes every
            // change of the currency wait for the rows that are being written (Support\EntryAccounts).
            $table->unique(['id', 'workspace_id', 'currency']);
        });

        TenantTable::enum('accounts', 'type', ['cash', 'bank', 'wallet', 'credit_card', 'custody']);
        TenantTable::enum('accounts', 'visibility', ['workspace', 'private']);
        DB::statement("alter table accounts add constraint accounts_owner_check check ((visibility = 'private') = (owner_user_id is not null))");
        DB::statement("alter table accounts add constraint accounts_holder_check check ((type = 'custody') = (holder_user_id is not null))");
        DB::statement("alter table accounts add constraint accounts_custody_shared_check check (type <> 'custody' or visibility = 'workspace')");
        DB::statement("alter table accounts add constraint accounts_card_opening_check check (type <> 'credit_card' or opening_balance_amount <= 0)");
        DB::statement("alter table accounts add constraint accounts_last_four_check check (last_four ~ '^[0-9]{4}$')");
        TenantTable::secure('accounts');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
