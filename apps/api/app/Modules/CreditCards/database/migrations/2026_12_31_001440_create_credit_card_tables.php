<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// What belongs to an account of the type credit_card. Nothing here says whose it is: that is for the account.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_cards', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('account_id')->unique();
            // That of the account, for every amount here.
            $table->char('currency', 3);
            $table->bigInteger('limit_amount');
            // 1 to 31. A shorter month has its last day.
            $table->smallInteger('statement_day');
            $table->smallInteger('due_day');
            $table->decimal('min_payment_percent', 5, 2);
            $table->decimal('monthly_interest_rate', 6, 4);
            $table->bigInteger('annual_fee_amount');
            $table->smallInteger('annual_fee_month')->nullable();
            $table->bigInteger('late_fee_amount');
            $table->decimal('cash_advance_fee_percent', 5, 2);
            $table->string('reward_type', 10);
            $table->decimal('reward_rate', 6, 4);
            $table->timestampsTz();
            self::ofAccount($table);
        });
        TenantTable::enum('credit_cards', 'reward_type', ['none', 'cashback', 'points']);
        foreach ([
            'days_check' => 'statement_day between 1 and 31 and due_day between 1 and 31',
            'amounts_check' => 'limit_amount > 0 and annual_fee_amount >= 0 and late_fee_amount >= 0',
            'percents_check' => 'min_payment_percent > 0 and min_payment_percent <= 100 and monthly_interest_rate >= 0 and cash_advance_fee_percent between 0 and 100 and reward_rate >= 0',
            'annual_fee_month_check' => 'annual_fee_month between 1 and 12 or (annual_fee_month is null and annual_fee_amount = 0)',
        ] as $name => $rule) {
            DB::statement("alter table credit_cards add constraint credit_cards_{$name} check ({$rule})");
        }
        TenantTable::secure('credit_cards');

        Schema::create('card_statements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('account_id');
            $table->char('currency', 3);
            $table->date('period_start_on');
            $table->date('period_end_on');
            $table->date('due_on');
            // As it was agreed on when this was closed.
            $table->decimal('min_payment_percent', 5, 2);
            // What it came to, from when it was paid on. Until then it is read from the transactions.
            $table->bigInteger('settled_balance_amount')->nullable();
            $table->timestampTz('due_announced_at')->nullable();
            $table->timestampsTz();
            self::ofAccount($table);
            $table->unique(['account_id', 'period_end_on']);
        });
        DB::statement('alter table card_statements add constraint card_statements_days_check check (period_start_on <= period_end_on and period_end_on < due_on)');
        TenantTable::secure('card_statements');

        Schema::create('card_rewards', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('account_id');
            $table->char('currency', 3);
            $table->string('kind', 10);
            // Minor units of the currency, or points.
            $table->bigInteger('value');
            $table->date('earned_on');
            $table->string('note', 200)->nullable();
            $table->timestampsTz();
            self::ofAccount($table);
            $table->index(['account_id', 'earned_on', 'id']);
        });
        TenantTable::enum('card_rewards', 'kind', ['cashback', 'points']);
        DB::statement('alter table card_rewards add constraint card_rewards_value_check check (value > 0)');
        TenantTable::secure('card_rewards');
    }

    public function down(): void
    {
        foreach (['card_rewards', 'card_statements', 'credit_cards'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private static function ofAccount(Blueprint $table): void
    {
        $table->foreign(['account_id', 'workspace_id', 'currency'])->references(['id', 'workspace_id', 'currency'])->on('accounts');
    }
};
