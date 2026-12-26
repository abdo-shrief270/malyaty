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
        Schema::create('contacts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('name', 150);
            // The name as it is sorted, and everything the search looks in, both folded by the application
            // (Support\SearchText): the database folds by its own locale, which may know only Latin letters.
            $table->string('name_key', 200);
            $table->text('search_key');
            $table->string('phone', 40)->nullable();
            $table->string('email', 254)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_client')->default(false);
            $table->boolean('is_vendor')->default(false);
            $table->boolean('is_employee')->default(false);
            $table->boolean('is_person')->default(false);
            $table->foreignUlid('linked_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_archived')->default(false);
            // Null when the member is gone: only `contacts.manage` changes it then.
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            // The target of foreign keys that keep a row and its contact in one workspace.
            $table->unique(['id', 'workspace_id']);
            $table->index(['workspace_id', 'name_key', 'id']);
        });

        DB::statement('alter table contacts add constraint contacts_role_check check (is_client or is_vendor or is_employee or is_person)');
        DB::statement('create unique index contacts_linked_user_unique on contacts (workspace_id, linked_user_id) where deleted_at is null');
        TenantTable::secure('contacts');
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
