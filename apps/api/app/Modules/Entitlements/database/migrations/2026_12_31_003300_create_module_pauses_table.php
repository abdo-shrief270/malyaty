<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A row is a module that is stopped for everybody. Of the platform, not of a workspace.
        Schema::create('module_pauses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('module_key', 64)->unique();
            // What people read. Null is the standard sentence.
            $table->string('message_ar', 200)->nullable();
            $table->string('message_en', 200)->nullable();
            $table->foreignUlid('paused_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('paused_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_pauses');
    }
};
