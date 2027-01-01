<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Numbers about the platform itself: nobody's data, and nothing that points at a person or a workspace.
        Schema::create('mail_days', function (Blueprint $table): void {
            // In UTC, as the mail service counts.
            $table->date('day')->primary();
            $table->unsignedInteger('sent');
            $table->timestampTz('last_at');
        });

        // The timetable as the scheduler knows it, for the web requests, which do not.
        Schema::create('timed_tasks', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->string('expression', 100);
            $table->string('timezone', 64);
            $table->timestampTz('last_run_at')->nullable();
            $table->string('last_result', 10)->nullable();
        });
        TenantTable::enum('timed_tasks', 'last_result', ['ok', 'failed']);
    }

    public function down(): void
    {
        Schema::dropIfExists('timed_tasks');
        Schema::dropIfExists('mail_days');
    }
};
