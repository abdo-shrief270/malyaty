<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Most lines have no project. `dues.project_id` has its index already.
        DB::statement('create index transaction_lines_project_id_index on transaction_lines (project_id) where project_id is not null');
        foreach (['transaction_lines', 'dues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreign(['project_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('projects'));
        }
    }

    public function down(): void
    {
        foreach (['transaction_lines', 'dues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropForeign(['project_id', 'workspace_id']));
        }
        DB::statement('drop index if exists transaction_lines_project_id_index');
    }
};
