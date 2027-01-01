<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null without an answer.
        Schema::table('feedback_items', fn (Blueprint $table) => $table->boolean('answer_emailed')->nullable());
        // What the audit log says of the last answer to each.
        DB::statement(<<<'SQL'
            update feedback_items i set answer_emailed = coalesce(
                (select (l.changes ->> 'emailed')::boolean from admin_audit_log l where l.action = 'feedback.answered' and l.subject_id = i.id order by l.id desc limit 1), false)
            where i.answer is not null
            SQL);
    }

    public function down(): void
    {
        Schema::table('feedback_items', fn (Blueprint $table) => $table->dropColumn('answer_emailed'));
    }
};
