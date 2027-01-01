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
        Schema::create('workspace_allowances', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('metric', 64);
            $table->bigInteger('amount');
            // The last day it counts, in the workspace's timezone. Null is until it is taken back.
            $table->date('until')->nullable();
            // For super-admins only: no answer to a member has it.
            $table->string('reason', 200);
            $table->foreignUlid('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'metric']);
        });
        DB::statement('alter table workspace_allowances add constraint workspace_allowances_amount_check check (amount > 0)');
        TenantTable::secure('workspace_allowances');
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_allowances');
    }
};
