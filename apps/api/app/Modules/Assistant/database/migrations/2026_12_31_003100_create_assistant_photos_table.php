<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In the database and not on a disk: whatever deletes the message, the chat, the agreement or the account takes the
        // photo with it, and there is no file to forget.
        Schema::create('assistant_photos', function (Blueprint $table) {
            $table->foreignUlid('message_id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('mime', 20);
            $table->binary('bytes');
            // SHA-256 of the file as it was sent, to know the same request again.
            $table->char('source_hash', 64);
            $table->timestampTz('created_at');
            $table->index(['workspace_id', 'created_at']);
            $table->foreign(['message_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('assistant_messages')->cascadeOnDelete();
        });
        TenantTable::enum('assistant_photos', 'mime', ['image/jpeg', 'image/png', 'image/webp']);
        TenantTable::secure('assistant_photos');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_photos');
    }
};
