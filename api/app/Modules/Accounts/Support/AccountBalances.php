<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The one way to move the balance of an account. Call it inside the transaction that posts, voids or changes the entry:
 *
 *     $balances->move($account->id, Money::of(-12500, 'EGP'));                              // an expense
 *     $balances->moveMany([[$from->id, $out->negated()], [$to->id, $in]]);                  // a transfer
 *
 * The sign is the change of the balance, on a credit card too: a purchase is negative, a payment positive.
 *
 * It does not ask who acts or whether the account is archived, because undoing an old entry must work, and it writes no
 * activity entry: the Action that moves the money does both. What a client chooses goes through EntryAccounts first.
 *
 * Give it all accounts of one transaction in one call. They are locked in the order of their ids, so two transfers in
 * opposite directions wait for each other instead of blocking each other for good; two calls would lose that order.
 * The lock is `for no key update`: it lets others hold the account for an entry of theirs (EntryAccounts) meanwhile.
 */
final class AccountBalances
{
    public function move(string $accountId, Money $change): Account
    {
        return $this->moveMany([[$accountId, $change]])[$accountId];
    }

    /**
     * @param  list<array{string, Money}>  $changes  account ids with the signed change, in the account's currency. An
     *                                               account can come more than once.
     * @return array<string, Account> by id, with the new balances
     *
     * @throws ApiException `422 balance_out_of_range`
     */
    public function moveMany(array $changes): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A balance moves only inside the transaction that writes the entry.');
        }

        $ids = array_values(array_unique(array_column($changes, 0)));
        $accounts = Account::query()->whereKey($ids)->orderBy('id')->lock('for no key update')->get()->keyBy('id')->all();
        if (($missing = array_diff($ids, array_keys($accounts))) !== []) {
            throw (new ModelNotFoundException)->setModel(Account::class, array_values($missing));
        }

        // Only the outcome has to fit, so the changes are added up first, with all digits.
        $sums = array_fill_keys($ids, '0');
        foreach ($changes as [$id, $change]) {
            if ($change->currency !== $accounts[$id]->currency) {
                throw new InvalidArgumentException("The account [{$id}] is in {$accounts[$id]->currency}, not {$change->currency}.");
            }
            $sums[$id] = bcadd($sums[$id], (string) $change->amount, 0);
        }
        foreach ($sums as $id => $sum) {
            $accounts[$id]->current_balance = self::sum($accounts[$id]->current_balance, $sum);
        }
        foreach ($accounts as $account) {
            $account->save();
        }

        return $accounts;
    }

    /**
     * @internal to this module
     *
     * @param  numeric-string  $change  minor units
     */
    public static function sum(Money $balance, string $change): Money
    {
        $sum = bcadd((string) $balance->amount, $change, 0);
        if (! AccountRules::fits($sum)) {
            throw ApiException::unprocessable('balance_out_of_range', __('accounts::errors.balance_out_of_range'), ['currency' => $balance->currency]);
        }

        return Money::of((int) $sum, $balance->currency);
    }
}
