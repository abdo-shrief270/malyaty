<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Platform tables: read by no member and in no workspace's answers. Somebody who signs up asks before they have one.
        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            TenantTable::workspaceColumn($table, nullable: true);
            $table->string('kind', 20);
            $table->string('status', 10);
            $table->string('model', 60);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->string('error', 100)->nullable();
            $table->timestampTz('created_at')->index();
        });
        TenantTable::enum('ai_jobs', 'kind', ['receipt', 'text', 'voice', 'assistant', 'onboarding']);
        TenantTable::enum('ai_jobs', 'status', ['done', 'failed']);

        Schema::create('ai_consents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->timestampTz('agreed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_consents');
        Schema::dropIfExists('ai_jobs');
    }
};
