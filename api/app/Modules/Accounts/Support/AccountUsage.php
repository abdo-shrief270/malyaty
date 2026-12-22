<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use Closure;

/**
 * Who uses an account. An account in use cannot be deleted or change its currency, and this module does not know the
 * tables of the others, so a module that stores an `account_id` registers a check in its service provider:
 *
 *     $this->app->make(AccountUsage::class)->register('transactions',
 *         fn (string $accountId): bool => Transaction::query()->withTrashed()->where('account_id', $accountId)->exists());
 *
 * The check runs with the workspace bound, inside the transaction that holds the account's row `for update`, and counts
 * every row, also the private and the deleted ones that could come back: the answer to the client says only that the
 * account is in use. A row that was written through EntryAccounts is either seen by the check or finds the account gone.
 * An account is deleted softly, so no foreign key speaks up for a module that forgot to register.
 */
final class AccountUsage
{
    /** @var array<string, Closure(string): bool> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(string): bool  $isUsed  gets the account's id
     */
    public function register(string $module, Closure $isUsed): void
    {
        $this->checks[$module] = $isUsed;
    }

    public function isUsed(Account $account): bool
    {
        // Something moved the balance, whoever forgot to say so.
        if (! $account->current_balance->equals($account->opening_balance)) {
            return true;
        }
        foreach ($this->checks as $isUsed) {
            if ($isUsed($account->id)) {
                return true;
            }
        }

        return false;
    }
}
