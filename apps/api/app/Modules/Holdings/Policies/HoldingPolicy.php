<?php

namespace App\Modules\Holdings\Policies;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/** As for accounts: a member changes what they added, `holdings.manage` reaches every shared one, and nobody reaches somebody else's private one. */
final class HoldingPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'holdings';
    }

    /** Hiding a shared one is up to who added it, sharing a private one up to its owner. `manage` does not help: it would take it away from everybody. */
    public function changeVisibility(Authenticatable $user, Holding $holding): bool
    {
        $decides = $holding->isPrivate() ? $holding->owner_user_id : $holding->created_by;

        return $this->update($user, $holding) && $decides === (string) $user->getAuthIdentifier();
    }
}
