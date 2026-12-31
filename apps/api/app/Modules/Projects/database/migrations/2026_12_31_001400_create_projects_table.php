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
        Schema::create('projects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('contact_id')->index();
            $table->string('name', 150);
            // The name as it is searched, Contacts' SearchText.
            $table->text('search_key');
            $table->string('status', 10)->default('active');
            $table->string('billing_type', 10);
            $table->char('currency', 3);
            $table->bigInteger('contract_amount')->nullable();
            $table->bigInteger('hourly_rate_amount')->nullable();
            $table->bigInteger('budget_amount')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->foreign(['contact_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('contacts');
            // The target of everything that belongs to a project.
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('projects', 'status', ['lead', 'active', 'paused', 'done', 'cancelled']);
        TenantTable::enum('projects', 'billing_type', ['fixed', 'hourly']);
        DB::statement('alter table projects add constraint projects_amounts_check check (contract_amount > 0 and hourly_rate_amount > 0 and budget_amount > 0)');
        DB::statement(<<<'SQL'
            alter table projects add constraint projects_billing_check
                check (case billing_type when 'hourly' then hourly_rate_amount is not null and contract_amount is null else true end)
            SQL);
        DB::statement('alter table projects add constraint projects_days_check check (ends_on >= starts_on)');
        TenantTable::secure('projects');

        Schema::create('project_milestones', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('project_id')->index();
            $table->string('title', 150);
            $table->bigInteger('amount');
            // That of the project.
            $table->char('currency', 3);
            $table->date('due_on')->nullable();
            $table->string('status', 10)->default('planned');
            // What the client owes for it by itself. While an invoice asks for it this one is cancelled, and stays to come back.
            $table->ulid('due_id')->nullable()->index();
            $table->timestampsTz();
            $table->foreign(['project_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('projects');
            $table->foreign(['due_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('dues');
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('project_milestones', 'status', ['planned', 'due', 'invoiced', 'paid']);
        DB::statement('alter table project_milestones add constraint project_milestones_amount_check check (amount > 0)');
        DB::statement(<<<'SQL'
            alter table project_milestones add constraint project_milestones_due_check
                check (case status when 'planned' then due_id is null when 'due' then due_id is not null else true end)
            SQL);
        TenantTable::secure('project_milestones');
    }

    public function down(): void
    {
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('projects');
    }
};
