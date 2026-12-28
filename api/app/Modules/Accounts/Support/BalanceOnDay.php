<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;

/**
 * What an account had at the end of a day: its balance without the posted transactions of later days. For the acting
 * member, who has to see the account.
 */
final class BalanceOnDay
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * @param  string  $day  Y-m-d, from the day of the opening balance to today in the workspace's timezone
     * @param  string  $field  where a `422 validation_failed` points when it is not
     *
     * @throws ApiException `422 validation_failed` or `balance_out_of_range`
     */
    public function of(Account $account, string $day, string $field = 'on'): Money
    {
        if ($day > $this->rates->today()) {
            throw AccountRules::invalid($field, 'day_has_not_come');
        }

        $userId = (string) $this->context->userId();
        // One query, so the balance and what is taken off it belong together whatever is being posted meanwhile.
        $row = Account::query()->visibleTo($userId)
            ->addSelect(['later' => Transaction::query()->visibleTo($userId)->posted()
                ->whereColumn('transactions.account_id', 'accounts.id')
                ->where('transactions.occurred_on', '>', $day)
                ->selectRaw("coalesce(sum(case transactions.direction when 'in' then -transactions.amount else transactions.amount end), 0)::text")])
            ->findOrFail($account->id);

        if ($day < $row->opening_on->toDateString()) {
            throw AccountRules::invalid($field, 'day_before_opening', ['day' => $row->opening_on->toDateString()]);
        }

        /** @var numeric-string $later what the later ones did to the balance, with the sign turned */
        $later = $row->getAttribute('later');

        return AccountBalances::sum($row->current_balance, $later);
    }
}
