<?php

namespace App\Modules\CreditCards\Policies;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/** Who sees an account sees its card. */
final class CreditCardPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'credit_cards';
    }

    /** Its settings and rewards: whoever may change the account, and `credit_cards.manage` for every shared one. */
    public function change(Authenticatable $user, Account $account): bool
    {
        return $this->may('view') && $this->reachable($user, $account) && ($this->may('manage') || Gate::forUser($user)->allows('update', $account));
    }
}
