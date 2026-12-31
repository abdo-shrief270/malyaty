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
        // Platform tables. The workspace only says where somebody was when they wrote, so it is no tenant's row and stays
        // when the workspace goes.
        Schema::create('feedback_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Null once the person is gone and their idea stayed.
            $table->foreignUlid('user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->foreignUlid('workspace_id')->nullable()->index()->constrained('workspaces')->nullOnDelete();
            $table->string('kind', 10);
            $table->string('title', 120);
            $table->text('body')->nullable();
            $table->string('status', 10)->default('new');
            $table->boolean('is_public')->default(false);
            $table->string('page', 100)->nullable();
            $table->string('platform', 10);
            $table->string('locale', 2);
            $table->text('answer')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        TenantTable::enum('feedback_items', 'kind', ['bug', 'idea', 'other']);
        TenantTable::enum('feedback_items', 'status', ['new', 'planned', 'done', 'declined']);
        TenantTable::enum('feedback_items', 'platform', ['web', 'android', 'ios']);
        DB::statement("alter table feedback_items add constraint feedback_items_public_check check (kind = 'idea' or not is_public)");

        Schema::create('feedback_votes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('item_id')->constrained('feedback_items')->cascadeOnDelete();
            $table->foreignUlid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['item_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_votes');
        Schema::dropIfExists('feedback_items');
    }
};
