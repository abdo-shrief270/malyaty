<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per time a super-admin acted as a user. The browser session points at its row, so closing the row closes
// the session; start and stop are also written to admin_audit_log. A global table, not tenant data.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_impersonations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('admin_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('reason');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            // The row the session has among the user's devices, under a name that says it is support.
            $table->foreignUlid('device_id')->nullable()->constrained('user_devices')->nullOnDelete();
            // The admin's own browser session, which became the user's: it ends too unless the admin stops in time.
            $table->foreignUlid('admin_device_id')->nullable()->constrained('user_devices')->nullOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('ended_reason', 16)->nullable();
            $table->index(['user_id', 'started_at']);
            $table->index(['admin_id', 'started_at']);
            $table->index(['ended_at', 'expires_at']);
        });
        TenantTable::enum('admin_impersonations', 'ended_reason', ['stopped', 'expired', 'session_ended']);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_impersonations');
    }
};
