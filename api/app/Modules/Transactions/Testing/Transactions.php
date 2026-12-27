<?php

namespace App\Modules\Transactions\Testing;

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\CreateTransfer;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Test helper for every module that builds on transactions:
 *
 *     $coffee = Transactions::expense($workspace, $account, 4500);                                        // posted, today
 *     $salary = Transactions::income($workspace, $account, 900000, ['occurred_on' => '2026-03-01'], as: $member);
 *     $draft = Transactions::expense($workspace, $account, 4500, ['status' => 'draft', 'lines' => [['category_id' => $id]]]);
 *     [$out, $in] = Transactions::transfer($workspace, $account, $other, 10000);
 *     Transactions::assertBalanced($workspace);                                                           // at the end
 *
 * @phpstan-type Details array{occurred_on?: string, description?: string|null, contact_id?: string|null, tag_ids?: list<string>, status?: string, source?: string, source_ref?: string|null, visibility?: string, fx_typed?: array{rate: string, per: string}|null}
 * @phpstan-type Lines list<array{category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>
 */
final class Transactions
{
    /**
     * @param  int  $amount  in minor units of the account's currency
     * @param  Details&array{lines?: Lines}  $data  more for CreateTransaction
     */
    public static function expense(Workspace $workspace, Account $account, int $amount = 1000, array $data = [], ?User $as = null): Transaction
    {
        return self::create($workspace, ['type' => Transaction::EXPENSE, 'account_id' => $account->id, 'amount' => Money::of($amount, $account->currency), ...$data], $as);
    }

    /**
     * @param  int  $amount  in minor units of the account's currency
     * @param  Details&array{lines?: Lines}  $data  more for CreateTransaction
     */
    public static function income(Workspace $workspace, Account $account, int $amount = 1000, array $data = [], ?User $as = null): Transaction
    {
        return self::create($workspace, ['type' => Transaction::INCOME, 'account_id' => $account->id, 'amount' => Money::of($amount, $account->currency), ...$data], $as);
    }

    /**
     * @param  int  $amount  in minor units of the currency of the first account
     * @param  Details&array{received?: Money}  $data  more for CreateTransfer; `received` when the currencies are different
     * @return array{Transaction, Transaction} the outgoing side and the other one
     */
    public static function transfer(Workspace $workspace, Account $from, Account $to, int $amount = 1000, array $data = [], ?User $as = null): array
    {
        $data = ['from_account_id' => $from->id, 'to_account_id' => $to->id, 'amount' => Money::of($amount, $from->currency), ...$data];
        $out = Tenants::within($workspace, fn () => app(CreateTransfer::class)->handle($data), as: $as ?? $workspace->owner);

        return [$out, $out->legs->firstOrFail(fn (Transaction $leg) => $leg->id !== $out->id)];
    }

    /** Every balance of the workspace is what was recorded, counted again without any code of the app. */
    public static function assertBalanced(Workspace $workspace): void
    {
        $off = Tenants::within($workspace, fn () => DB::select(<<<'SQL'
            select a.id, a.current_balance_amount as balance, a.opening_balance_amount + coalesce(sum(case t.direction when 'in' then t.amount else -t.amount end), 0) as recorded
            from accounts a left join transactions t on t.account_id = a.id and t.status = 'posted'
            where a.workspace_id = ?
            group by a.id, a.current_balance_amount, a.opening_balance_amount
            having a.current_balance_amount <> a.opening_balance_amount + coalesce(sum(case t.direction when 'in' then t.amount else -t.amount end), 0)
            SQL, [$workspace->id]));
        Assert::assertSame([], array_map(fn (object $row) => (array) $row, $off), 'A balance is not the sum of its transactions.');

        $split = Tenants::within($workspace, fn () => DB::select(<<<'SQL'
            select t.id from transactions t left join transaction_lines l on l.transaction_id = t.id
            where t.workspace_id = ?
            group by t.id, t.amount, t.base_amount
            having t.amount is distinct from sum(l.amount) or t.base_amount is distinct from sum(l.base_amount)
            SQL, [$workspace->id]));
        Assert::assertSame([], array_column($split, 'id'), 'The lines of a transaction do not add up to it.');
    }

    /**
     * @param  Details&array{type: string, account_id: string, amount: Money, lines?: Lines}  $data
     */
    private static function create(Workspace $workspace, array $data, ?User $as): Transaction
    {
        return Tenants::within($workspace, fn () => app(CreateTransaction::class)->handle($data), as: $as ?? $workspace->owner);
    }
}
