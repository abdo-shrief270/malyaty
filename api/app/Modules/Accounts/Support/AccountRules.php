<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;

/** What the Actions that create and change an account share. */
final class AccountRules
{
    /** The largest whole number that JavaScript holds exactly. No balance goes beyond it in either direction. */
    public const int MAX_AMOUNT = 9_007_199_254_740_991;

    public static function checkOpeningBalance(Money $balance, string $currency, string $type): void
    {
        $problem = match (true) {
            $balance->currency !== $currency => 'opening_balance_currency',
            ! self::fits((string) $balance->amount) => 'opening_balance_too_large',
            $type === Account::CREDIT_CARD && $balance->isPositive() => 'opening_balance_of_card',
            default => null,
        };
        if ($problem !== null) {
            throw self::invalid('opening_balance', $problem);
        }
    }

    /**
     * @param  numeric-string  $amount  minor units
     */
    public static function fits(string $amount): bool
    {
        return bccomp($amount, (string) self::MAX_AMOUNT) <= 0 && bccomp($amount, (string) -self::MAX_AMOUNT) >= 0;
    }

    /**
     * The end of the list, for a new account or one that is being shared.
     *
     * A shared account goes after the shared ones only. Everybody reads its position, and one that counted private
     * accounts would tell the others how many there are.
     *
     * @param  string|null  $ownerId  whose private account it is, or null for a shared one
     */
    public static function lastPosition(?string $ownerId): int
    {
        $accounts = Account::query();
        $ownerId === null ? $accounts->where('visibility', Account::VISIBILITY_WORKSPACE) : $accounts->visibleTo($ownerId);

        return min((int) $accounts->max('sort') + 1, Account::MAX_SORT);
    }

    /**
     * `422 validation_failed` on a field, with a message of this module.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function invalid(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [__('accounts::errors.'.$message, $replace)]]]);
    }
}
