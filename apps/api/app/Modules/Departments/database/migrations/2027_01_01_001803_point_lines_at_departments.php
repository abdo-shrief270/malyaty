<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Most rows have none.
        DB::statement('create index transaction_lines_department_id_index on transaction_lines (department_id) where department_id is not null');
        Schema::table('transaction_lines', fn (Blueprint $table) => $table->foreign(['department_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('departments'));
    }

    public function down(): void
    {
        Schema::table('transaction_lines', fn (Blueprint $table) => $table->dropForeign(['department_id', 'workspace_id']));
        DB::statement('drop index if exists transaction_lines_department_id_index');
    }
};
