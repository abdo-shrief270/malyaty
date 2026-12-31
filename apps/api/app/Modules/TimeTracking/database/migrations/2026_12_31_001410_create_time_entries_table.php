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
        Schema::create('time_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('project_id')->index();
            // Who worked. A user is never deleted for good, so the time stays with them.
            $table->foreignUlid('user_id')->constrained('users');
            $table->date('worked_on');
            $table->smallInteger('minutes');
            $table->string('note', 500)->nullable();
            $table->boolean('is_billable')->default(true);
            $table->timestampsTz();
            $table->foreign(['project_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('projects');
            $table->index(['workspace_id', 'worked_on', 'id']);
        });
        DB::statement('alter table time_entries add constraint time_entries_minutes_check check (minutes between 1 and 1440)');
        TenantTable::secure('time_entries');
    }

    public function down(): void
    {
        Schema::dropIfExists('time_entries');
    }
};
