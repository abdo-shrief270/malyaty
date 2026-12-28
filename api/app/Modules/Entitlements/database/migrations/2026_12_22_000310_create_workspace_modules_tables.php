<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_modules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('module_key', 64);
            $table->boolean('enabled')->default(false);
            $table->string('enabled_via', 16)->nullable();
            $table->foreignUlid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('enabled_at')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'module_key']);
        });
        TenantTable::enum('workspace_modules', 'enabled_via', ['onboarding', 'manual', 'auto', 'suggestion']);
        TenantTable::secure('workspace_modules');

        Schema::create('user_ui_prefs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->jsonb('hidden_modules')->default('[]');
            $table->jsonb('dashboard_layout')->default('{}');
            $table->jsonb('nav_order')->default('[]');
            $table->jsonb('quick_actions')->default('[]');
            $table->timestampsTz();
            $table->unique(['workspace_id', 'user_id']);
        });
        TenantTable::secure('user_ui_prefs');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_ui_prefs');
        Schema::dropIfExists('workspace_modules');
    }
};
