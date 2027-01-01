<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Most lines have none.
        DB::statement('create index transaction_lines_cost_center_id_index on transaction_lines (cost_center_id) where cost_center_id is not null');
        Schema::table('transaction_lines', fn (Blueprint $table) => $table->foreign(['cost_center_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('cost_centers'));
    }

    public function down(): void
    {
        Schema::table('transaction_lines', fn (Blueprint $table) => $table->dropForeign(['cost_center_id', 'workspace_id']));
        DB::statement('drop index if exists transaction_lines_cost_center_id_index');
    }
};
