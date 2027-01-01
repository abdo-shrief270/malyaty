<?php

namespace App\Modules\CreditCards\Listeners;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Kernel\Http\Errors\ApiException;

/**
 * The card goes with its account. Whether it is private, archived or there at all is asked of the account each time, so only two things are
 * left: its rows go when it is deleted, and its currency is fixed, because every amount of the settings is in it. Both inside the
 * transaction that changes the account, which holds it.
 */
final class FollowAccount
{
    private const array ROWS = [CardReward::class, CardStatement::class, CreditCard::class];

    public function updating(Account $account): void
    {
        if ($account->isDirty('currency') && $account->type === Account::CREDIT_CARD
            && array_any(self::ROWS, fn (string $model): bool => $model::query()->where('account_id', $account->id)->exists())) {
            throw ApiException::conflict('account_in_use', (string) __('accounts::errors.account_currency_in_use'));
        }
    }

    public function deleted(Account $account): void
    {
        if ($account->type === Account::CREDIT_CARD) {
            foreach (self::ROWS as $model) {
                $model::query()->where('account_id', $account->id)->delete();
            }
        }
    }
}
