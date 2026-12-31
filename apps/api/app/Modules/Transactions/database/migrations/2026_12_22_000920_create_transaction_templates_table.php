<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            // Whose own template it is; null when it is shared.
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            // The fields of a request. What they name is checked when the template is used, so nothing is kept for it.
            $table->jsonb('payload');
            $table->boolean('is_favorite')->default(false);
            $table->unsignedInteger('sort')->default(0);
            // Who may change a shared one without `transactions.manage`.
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['workspace_id', 'sort', 'id']);
        });
        TenantTable::secure('transaction_templates');
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_templates');
    }
};
