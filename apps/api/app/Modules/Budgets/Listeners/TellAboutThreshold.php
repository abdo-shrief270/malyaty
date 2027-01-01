<?php

namespace App\Modules\Budgets\Listeners;

use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Support\BudgetNotifications;
use App\Modules\Notifications\Jobs\TellMembers;
use App\Modules\Notifications\Support\Days;

/** Spending reached a threshold. Whoever spent it is told too. Whom it is for is read from the alert, for each member. */
final class TellAboutThreshold
{
    public function handle(BudgetThresholdReached $event): void
    {
        TellMembers::dispatch($event->workspaceId, BudgetNotifications::THRESHOLD, $event->alertId, Days::today());
    }
}
