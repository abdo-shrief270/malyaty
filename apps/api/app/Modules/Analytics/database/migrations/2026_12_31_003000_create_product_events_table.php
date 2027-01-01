<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // docs/02-data-model.md §O. Not a tenant table: it is read across workspaces, by the super-admin panel only.
        Schema::create('product_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('workspace_id')->nullable()->constrained('workspaces')->cascadeOnDelete();
            $table->string('name', 64);
            $table->jsonb('props')->default('{}');
            $table->timestampTz('occurred_at');
            // For what counts once a day: a second one with the same key is not written.
            $table->string('once_key')->nullable()->unique();

            $table->index(['name', 'occurred_at']);
            $table->index(['user_id', 'name', 'occurred_at']);
            $table->index('workspace_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_events');
    }
};
