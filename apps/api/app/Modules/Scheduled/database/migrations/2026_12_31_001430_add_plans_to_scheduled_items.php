<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// What is paid in parts: loans, instalments and a gam'eya.
return new class extends Migration
{
    private const array KINDS = ['salary', 'recurring_income', 'recurring_expense', 'subscription', 'variable_bill'];

    private const array PLANS = ['loan', 'installment', 'card_installment', 'gameya'];

    public function up(): void
    {
        $this->kinds([...self::KINDS, ...self::PLANS], "kind = 'loan' or (direction = 'inflow') = (kind in ('salary', 'recurring_income'))");
        Schema::table('scheduled_items', function (Blueprint $table) {
            // Without interest and fee: the principal of a loan, else all payments together. Set exactly for what is paid in parts.
            $table->bigInteger('total_amount')->nullable();
            // Percent a year.
            $table->decimal('annual_rate', 7, 4)->nullable();
            $table->string('rate_method', 10)->nullable();
            // How many were paid before the app was used. They have no occurrence.
            $table->smallInteger('paid_before')->default(0);
            // Of a gam'eya: the period in which the pot comes in, counted with `paid_before`.
            $table->smallInteger('turn')->nullable();
            // What the bank takes once for instalments on a card, with the first payment.
            $table->bigInteger('fee_amount')->nullable();
        });
        foreach ([
            'plan_check' => "(total_amount is not null) = (kind in ('loan', 'installment', 'card_installment', 'gameya')) and (total_amount is null or (total_amount > 0 and num_nonnulls(ends_on, total_occurrences) = 1))",
            'loan_check' => "case when kind = 'loan' then annual_rate >= 0 and rate_method in ('flat', 'reducing') else annual_rate is null and rate_method is null end",
            'turn_check' => "case when kind = 'gameya' then turn > 0 else turn is null end",
            'fee_check' => "fee_amount is null or (kind = 'card_installment' and fee_amount > 0 and paid_before = 0)",
            'paid_before_check' => 'paid_before >= 0 and (paid_before = 0 or total_amount is not null)',
        ] as $name => $rule) {
            DB::statement("alter table scheduled_items add constraint scheduled_items_{$name} check ({$rule})");
        }

        Schema::table('scheduled_occurrences', function (Blueprint $table) {
            // That of its item, but for the turn of a gam'eya, which comes in.
            $table->string('direction', 7)->nullable();
            // The part that is paid off, and the interest or fee on top of it. `amount` is both.
            $table->bigInteger('principal_amount')->nullable();
            $table->bigInteger('interest_amount')->nullable();
            // The occurrence whose transaction paid all that was left. This one is skipped because of it.
            $table->ulid('settled_with_id')->nullable()->index();
            $table->dropUnique(['scheduled_item_id', 'due_on']);
        });
        DB::statement("select set_config('app.tenancy_bypass', 'on', true)");
        DB::statement('update scheduled_occurrences set direction = i.direction from scheduled_items i where i.id = scheduled_item_id');
        DB::statement("select set_config('app.tenancy_bypass', '', true)");
        Schema::table('scheduled_occurrences', function (Blueprint $table) {
            $table->string('direction', 7)->nullable(false)->change();
            $table->unique(['scheduled_item_id', 'due_on', 'direction']);
        });
        TenantTable::enum('scheduled_occurrences', 'direction', ['inflow', 'outflow']);
        DB::statement('alter table scheduled_occurrences add constraint scheduled_occurrences_parts_check check (principal_amount >= 0 and interest_amount >= 0 and (interest_amount is null or principal_amount is not null) and (principal_amount is null or amount = principal_amount + coalesce(interest_amount, 0)))');
        DB::statement("alter table scheduled_occurrences add constraint scheduled_occurrences_settled_check check (settled_with_id is null or status = 'skipped')");
    }

    public function down(): void
    {
        DB::statement("select set_config('app.tenancy_bypass', 'on', true)");
        DB::table('scheduled_items')->whereIn('kind', self::PLANS)->delete();
        DB::statement("select set_config('app.tenancy_bypass', '', true)");
        Schema::table('scheduled_occurrences', function (Blueprint $table) {
            $table->dropUnique(['scheduled_item_id', 'due_on', 'direction']);
            // Their constraints go along.
            $table->dropColumn(['direction', 'principal_amount', 'interest_amount', 'settled_with_id']);
            $table->unique(['scheduled_item_id', 'due_on']);
        });
        Schema::table('scheduled_items', function (Blueprint $table) {
            $table->dropColumn(['total_amount', 'annual_rate', 'rate_method', 'paid_before', 'turn', 'fee_amount']);
        });
        $this->kinds(self::KINDS, "(direction = 'inflow') = (kind in ('salary', 'recurring_income'))");
    }

    /**
     * @param  list<string>  $kinds
     */
    private function kinds(array $kinds, string $directions): void
    {
        DB::statement('alter table scheduled_items drop constraint scheduled_items_kind_check, drop constraint scheduled_items_kind_direction_check');
        TenantTable::enum('scheduled_items', 'kind', $kinds);
        DB::statement("alter table scheduled_items add constraint scheduled_items_kind_direction_check check ({$directions})");
    }
};
