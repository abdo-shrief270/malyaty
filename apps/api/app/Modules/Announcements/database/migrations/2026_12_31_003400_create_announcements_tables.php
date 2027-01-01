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
        // Platform tables: no workspace has a part in them.
        Schema::create('announcements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('text_ar', 200)->nullable();
            $table->string('text_en', 200)->nullable();
            $table->string('audience', 10)->default('all');
            $table->string('opens', 100)->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            // Empty for a draft.
            $table->timestampTz('published_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        TenantTable::enum('announcements', 'audience', ['all', 'personal', 'freelance', 'company']);
        DB::statement('alter table announcements add constraint announcements_published_check check (published_at is null or (text_ar is not null and text_en is not null))');
        DB::statement('alter table announcements add constraint announcements_ends_check check (ends_at > starts_at)');

        Schema::create('announcement_people', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('announcement_id')->constrained('announcements')->cascadeOnDelete();
            $table->foreignUlid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('seen_at');
            $table->timestampTz('closed_at')->nullable();
            $table->unique(['announcement_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_people');
        Schema::dropIfExists('announcements');
    }
};
