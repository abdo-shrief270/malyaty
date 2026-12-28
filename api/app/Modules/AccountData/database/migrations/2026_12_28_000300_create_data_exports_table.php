<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One copy of a user's data, over all their workspaces: a global table, not tenant data. A user has one at a time.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_exports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16);
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->bigInteger('size')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampsTz();
            $table->unique('user_id');
        });
        TenantTable::enum('data_exports', 'status', ['queued', 'ready', 'failed']);
    }

    public function down(): void
    {
        Schema::dropIfExists('data_exports');
    }
};
