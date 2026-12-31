<?php

namespace App\Modules\Accounts\Policies;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * A member changes and deletes the accounts they created, `accounts.manage` reaches every shared one, and nobody
 * reaches a private account of somebody else.
 */
final class AccountPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'accounts';
    }

    /**
     * Hiding a shared account is up to who created it, sharing a private one up to its owner. `manage` does not help:
     * a manager would take an account away from everybody, themselves included. A custody is company money that
     * the company has to see.
     */
    public function changeVisibility(Authenticatable $user, Account $account): bool
    {
        $decides = $account->isPrivate() ? $account->owner_user_id : $account->created_by;

        return $this->update($user, $account) && ! $account->isCustody() && $decides === (string) $user->getAuthIdentifier();
    }

    /**
     * Comparing its balance with the real one. That changes nothing of the account itself: it records a transaction, so
     * whoever may record one in it may do this. An archived account is refused by the Action, with a reason.
     */
    public function reconcile(Authenticatable $user, Account $account): bool
    {
        return $this->view($user, $account) && Gate::forUser($user)->allows('create', Transaction::class);
    }
}
