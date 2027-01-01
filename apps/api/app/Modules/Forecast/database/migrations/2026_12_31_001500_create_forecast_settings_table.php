<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('card_payment', 10)->default('full');
            $table->boolean('with_goals')->default(false);
            $table->timestampsTz();
            $table->unique('workspace_id');
        });
        TenantTable::enum('forecast_settings', 'card_payment', ['full', 'minimum']);
        TenantTable::secure('forecast_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_settings');
    }
};
