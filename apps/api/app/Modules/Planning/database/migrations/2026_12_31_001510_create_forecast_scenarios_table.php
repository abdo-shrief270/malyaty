<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_scenarios', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // Whose own it is. Nobody else sees it.
            $table->foreignUlid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->string('name', 150);
            // The changes in their order. The scheduled items in them are only ids, which may be gone.
            $table->jsonb('adjustments');
            $table->timestampsTz();
            $table->index(['workspace_id', 'user_id', 'id']);
        });
        TenantTable::secure('forecast_scenarios');
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_scenarios');
    }
};
