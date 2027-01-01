<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * What the accounts a member sees held at the end of some days, the archived ones too. Counted back from the balance of now, so today needs no
 * transaction and a day of last year only the ones since.
 *
 * @phpstan-type Balance object{id: string, name: string, type: string, currency: string, opening_on: string, balances: array<string, int>}
 */
final class Balances
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  non-empty-list<string>  $days  the earliest first
     * @return list<Balance> with the balance of each day, zero before the account was opened
     */
    public function on(array $days): array
    {
        $userId = (string) $this->context->userId();
        // For each account, what came after the first n days and not after one more.
        $since = Transaction::query()->visibleTo($userId)->posted()
            ->where('transactions.occurred_on', '>', $days[0])
            ->selectRaw('transactions.account_id, width_bucket(transactions.occurred_on - 1, ?::date[]) as days_before', ['{'.implode(',', $days).'}'])
            ->selectRaw("sum(case transactions.direction when 'in' then transactions.amount else -transactions.amount end) as change")
            ->groupBy('transactions.account_id', 'days_before');

        // One query for both, so that they agree whatever is being recorded meanwhile.
        /** @var Collection<int, object{id: string, name: string, type: string, currency: string, opening_on: string, opening: int, balance: int, days_before: int|null, change: numeric-string|null}> $rows */
        $rows = ManyRows::read(fn () => Account::query()->visibleTo($userId)->toBase()
            ->leftJoinSub($since->toBase(), 'since', 'since.account_id', '=', 'accounts.id')
            ->select(['accounts.id', 'accounts.name', 'accounts.type', 'accounts.currency', 'accounts.opening_on', 'since.days_before', 'since.change'])
            ->selectRaw('accounts.opening_balance_amount as opening, accounts.current_balance_amount as balance')
            ->orderBy('accounts.id')
            ->get());

        $accounts = [];
        foreach ($rows->groupBy('id') as $changes) {
            $account = $changes[0];
            $balances = [];
            foreach ($days as $index => $day) {
                $later = (int) $changes->sum(fn (object $row): int => $row->days_before > $index ? (int) $row->change : 0);
                $balances[$day] = $account->opening_on <= $day ? $account->balance - $later : $account->balance - $account->opening - $later;
            }
            $accounts[] = (object) ['id' => $account->id, 'name' => $account->name, 'type' => $account->type, 'currency' => $account->currency, 'opening_on' => $account->opening_on, 'balances' => $balances];
        }

        return $accounts;
    }
}
