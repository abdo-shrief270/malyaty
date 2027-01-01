<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Made from what one member may see, private accounts included: never shown to another.
        Schema::create('assistant_insights', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // As for a chat: gone with the agreement, in every workspace.
            $table->foreignUlid('user_id')->constrained('ai_consents', 'user_id')->cascadeOnDelete();
            $table->char('month', 7);
            // New each time it is asked for, so that a job of an earlier time finds nothing to write to.
            $table->ulid('ask_id')->unique();
            $table->string('status', 10);
            $table->string('error', 40)->nullable();
            $table->string('headline', 300)->nullable();
            $table->jsonb('points')->nullable();
            $table->timestampTz('asked_at');
            $table->timestampTz('written_at')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'user_id', 'month']);
            $table->index('user_id');
        });
        TenantTable::enum('assistant_insights', 'status', ['thinking', 'done', 'failed']);
        TenantTable::secure('assistant_insights');

        $this->kinds(['receipt', 'text', 'voice', 'assistant', 'onboarding', 'insight']);
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_insights');
        DB::table('ai_jobs')->where('kind', 'insight')->delete();
        $this->kinds(['receipt', 'text', 'voice', 'assistant', 'onboarding']);
    }

    /** @param  list<string>  $kinds  of `ai_jobs` */
    private function kinds(array $kinds): void
    {
        DB::statement('alter table ai_jobs drop constraint ai_jobs_kind_check');
        TenantTable::enum('ai_jobs', 'kind', $kinds);
    }
};
