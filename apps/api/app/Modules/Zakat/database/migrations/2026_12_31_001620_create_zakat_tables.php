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
        // All of it belongs to one member and is never shown to another.
        Schema::create('zakat_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('owner_user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->string('nisab_basis', 6);
            $table->string('calendar', 9);
            // The day the year began. Zakat is due on the same day of each year.
            $table->date('hawl_starts_on')->nullable();
            // What counts against the default: { account: { id: bool }, holding: {...}, due: {...} }.
            $table->jsonb('rules');
            $table->timestampsTz();
            $table->unique(['workspace_id', 'owner_user_id']);
        });

        Schema::create('zakat_calculations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('owner_user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->date('calculated_on');
            $table->date('due_on');
            $table->string('calendar', 9);
            $table->string('nisab_basis', 6);
            // In the currency of the workspace, as every amount here.
            $table->char('currency', 3);
            $table->bigInteger('zakatable_amount');
            $table->bigInteger('nisab_amount');
            $table->bigInteger('due_amount');
            // { counted: [{ kind, count, amount }], deducted: [...] }. No names: they can be hidden from this member later.
            $table->jsonb('breakdown');
            $table->timestampsTz();
            $table->unique(['workspace_id', 'owner_user_id', 'due_on']);
            $table->unique(['id', 'workspace_id']);
        });

        foreach (['zakat_profiles', 'zakat_calculations'] as $name) {
            TenantTable::enum($name, 'nisab_basis', ['gold', 'silver']);
            TenantTable::enum($name, 'calendar', ['hijri', 'gregorian']);
            TenantTable::secure($name);
        }

        Schema::create('zakat_payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('calculation_id');
            // What was paid is what the transaction says while it is posted.
            $table->ulid('transaction_id')->unique();
            $table->timestampsTz();
            $table->index('calculation_id');
            $table->foreign(['calculation_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('zakat_calculations')->cascadeOnDelete();
            $table->foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions')->cascadeOnDelete();
        });
        TenantTable::secure('zakat_payments');

        // The category "Zakat" that workspaces had from the start becomes the one payments are recorded in, so that there are not two.
        DB::select("select set_config('app.tenancy_bypass', 'on', true)");
        DB::statement("update categories set system_key = 'zakat' where id in (select min(id) from categories where default_key = 'zakat' and not is_archived and system_key is null group by workspace_id)");
        DB::select("select set_config('app.tenancy_bypass', '', true)");
    }

    public function down(): void
    {
        foreach (['zakat_payments', 'zakat_calculations', 'zakat_profiles'] as $name) {
            Schema::dropIfExists($name);
        }
        DB::select("select set_config('app.tenancy_bypass', 'on', true)");
        DB::statement("update categories set system_key = null, default_key = 'zakat' where system_key = 'zakat'");
        DB::select("select set_config('app.tenancy_bypass', '', true)");
    }
};
