<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for the whole platform, made by the first change.
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->default(1)->primary();
            $table->boolean('is_enabled')->default(true);
            $table->unsignedBigInteger('monthly_limit_micros')->nullable();
            // The month (2026-12) the emails about the limit were sent for.
            $table->char('warned_for', 7)->nullable();
            $table->char('stopped_for', 7)->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('updated_at')->nullable();
        });
        DB::statement('alter table ai_settings add constraint ai_settings_one_row_check check (id = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_settings');
    }
};
