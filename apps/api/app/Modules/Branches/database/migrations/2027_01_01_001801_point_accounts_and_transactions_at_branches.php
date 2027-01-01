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
        DB::statement('create index accounts_branch_id_index on accounts (branch_id) where branch_id is not null');
        Schema::table('accounts', fn (Blueprint $table) => $table->foreign(['branch_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('branches'));
        DB::statement('create index transactions_branch_id_index on transactions (branch_id) where branch_id is not null');
        Schema::table('transactions', fn (Blueprint $table) => $table->foreign(['branch_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('branches'));
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropForeign(['branch_id', 'workspace_id']));
        DB::statement('drop index if exists transactions_branch_id_index');
        Schema::table('accounts', fn (Blueprint $table) => $table->dropForeign(['branch_id', 'workspace_id']));
        DB::statement('drop index if exists accounts_branch_id_index');
    }
};
