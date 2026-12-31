<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // All three belong to one member and are never shown to another.
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // No chat without the user's agreement: taking it back deletes them, in every workspace.
            $table->foreignUlid('user_id')->constrained('ai_consents', 'user_id')->cascadeOnDelete();
            $table->string('title', 100);
            $table->timestampTz('last_message_at');
            $table->timestampsTz();
            $table->unique(['id', 'workspace_id']);
            $table->index(['workspace_id', 'user_id', 'last_message_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('conversation_id');
            $table->string('role', 10);
            $table->text('content');
            $table->jsonb('figure')->nullable();
            $table->jsonb('suggestions')->nullable();
            $table->string('status', 10);
            $table->string('error', 40)->nullable();
            // Hashed with the member and the chat.
            $table->char('idempotency_key', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'workspace_id']);
            $table->index(['conversation_id', 'id']);
            $table->unique(['workspace_id', 'idempotency_key']);
            $table->foreign(['conversation_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('assistant_conversations')->cascadeOnDelete();
        });
        TenantTable::enum('assistant_messages', 'role', ['user', 'assistant']);
        TenantTable::enum('assistant_messages', 'status', ['thinking', 'done', 'failed']);

        Schema::create('assistant_actions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('message_id');
            $table->string('tool', 40);
            $table->jsonb('input');
            $table->jsonb('card');
            $table->string('status', 10);
            $table->string('error', 500)->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index('message_id');
            $table->foreign(['message_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('assistant_messages')->cascadeOnDelete();
        });
        TenantTable::enum('assistant_actions', 'status', ['proposed', 'done', 'dismissed', 'failed']);

        foreach (['assistant_conversations', 'assistant_messages', 'assistant_actions'] as $table) {
            TenantTable::secure($table);
        }

        $this->switchOnEverywhere();
    }

    /** New workspaces start with it (PersonaDefaults). The ones that are there already get it now, and can switch it off. */
    private function switchOnEverywhere(): void
    {
        DB::transaction(function (): void {
            DB::statement("select set_config('app.tenancy_bypass', 'on', true)");
            foreach (DB::table('workspaces')->orderBy('id')->pluck('id')->chunk(500) as $ids) {
                DB::table('workspace_modules')->insertOrIgnore($ids->map(fn (string $id) => [
                    'id' => strtolower((string) Str::ulid()), 'workspace_id' => $id, 'module_key' => 'assistant', 'enabled' => true,
                    'enabled_via' => 'onboarding', 'enabled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ])->values()->all());
            }
            DB::statement("select set_config('app.tenancy_bypass', '', true)");
        });
    }

    public function down(): void
    {
        foreach (['assistant_actions', 'assistant_messages', 'assistant_conversations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
