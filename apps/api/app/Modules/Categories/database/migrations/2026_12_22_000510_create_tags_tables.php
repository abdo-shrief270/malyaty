<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('name', 50);
            // The name as it is compared (Models\Tag::keyOf). Made by the application, because the database folds case
            // by its own locale, which may know only Latin letters. Longer than the name: one character of it can
            // stand for up to eighteen.
            $table->string('name_key', 900);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'name_key']);
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::secure('tags');

        Schema::create('taggables', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('tag_id');
            // The morph map alias of the tagged model, never a class name (Actions\SyncTags checks it).
            $table->string('taggable_type', 50);
            $table->ulid('taggable_id');
            $table->timestampsTz();
            // Tag and link are in the same workspace, and the links go with the tag.
            $table->foreign(['tag_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('tags')->cascadeOnDelete();
            $table->unique(['tag_id', 'taggable_type', 'taggable_id']);
            $table->index(['workspace_id', 'taggable_type', 'taggable_id']);
        });
        TenantTable::secure('taggables');
    }

    public function down(): void
    {
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('tags');
    }
};
