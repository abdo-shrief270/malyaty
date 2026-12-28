<?php

namespace App\Modules\Transactions\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Everybody reads the shared templates and their own. A member changes what they made, `transactions.manage` reaches every
 * shared one, and somebody else's own template is out of reach.
 */
final class TransactionTemplatePolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'transactions';
    }

    /** Sharing, and taking back what is shared: only who made it. A manager would take it away from everybody. */
    public function share(Authenticatable $user, TransactionTemplate $template): bool
    {
        return $this->update($user, $template) && $template->created_by === (string) $user->getAuthIdentifier();
    }
}
