<?php

namespace App\Modules\Holdings\Listeners;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Holdings\Support\PayoutPlan;

/**
 * A scheduled item is shared with its account, so everybody would read there what a private holding is called and pays. Its plan goes before
 * that, while it is still private: this listens before Scheduled does, whose provider comes later. Also with the module switched off.
 */
final class DropPayoutPlans
{
    public function __construct(private readonly PayoutPlan $plans) {}

    public function handle(AccountVisibilityChanged $event): void
    {
        if (! $event->account->isPrivate()) {
            $this->plans->dropOn($event->account->id);
        }
    }
}
