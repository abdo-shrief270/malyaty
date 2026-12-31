<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_responses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('path', 10);
            $table->string('persona', 20)->nullable();
            $table->jsonb('answers');
            $table->jsonb('resulting_modules');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
        });
        TenantTable::enum('onboarding_responses', 'path', ['persona', 'ai', 'manual', 'skip']);
        TenantTable::secure('onboarding_responses');
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_responses');
    }
};
