<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// docs/02-data-model.md §A. One row per place a user is signed in: a browser session or a mobile app's token.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('platform', 16);
            $table->string('name');
            $table->text('push_token')->nullable();
            $table->foreignId('token_id')->nullable()->unique()->constrained('personal_access_tokens')->nullOnDelete();
            $table->timestampTz('last_seen_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'revoked_at']);
        });
        TenantTable::enum('user_devices', 'platform', ['web', 'android', 'ios']);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
    }
};
