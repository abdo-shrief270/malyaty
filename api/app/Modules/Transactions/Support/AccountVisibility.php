<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Transactions\Models\Transaction;

/**
 * Who sees a transaction: a transaction is private exactly when its account is, and then belongs to the owner of the
 * account. This class is the one place that says so, together with Actions\FollowAccountVisibility for an account that is
 * hidden or shared later. Everything that reads goes by the `visibility` and `owner_user_id` of the transaction itself, so
 * a softer rule would be made here and nowhere else.
 */
final class AccountVisibility
{
    /**
     * Gives the transaction the visibility of the account it is recorded in.
     *
     * @param  string|null  $requested  what the request asked for, if it did
     * @param  string|null  $userId  who is doing this
     */
    public static function give(Transaction $transaction, Account $account, ?string $requested, ?string $userId): void
    {
        self::check($account->visibility, $requested);

        // The same as for an account: a manager would take an entry of somebody else away from everybody, that member
        // included.
        if ($transaction->exists && ! $transaction->isPrivate() && $account->isPrivate() && ($userId === null || $transaction->created_by !== $userId)) {
            throw Refused::ofSomebodyElse();
        }

        $transaction->fill(['visibility' => $account->visibility, 'owner_user_id' => $account->owner_user_id]);
    }

    /**
     * @param  string  $actual  the visibility of the account
     *
     * @throws ApiException `422 visibility_follows_account`
     */
    public static function check(string $actual, ?string $requested): void
    {
        if ($requested !== null && $requested !== $actual) {
            throw ApiException::unprocessable(
                'visibility_follows_account',
                __('transactions::errors.visibility_follows_account_'.$actual),
                ['visibility' => $actual],
            );
        }
    }
}
