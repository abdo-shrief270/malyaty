<?php

namespace App\Modules\CostCenters\Policies;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/** Whoever may make cost centers adds reminders to every one of them, and changes those they made. */
final class AssetReminderPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'cost_centers';
    }

    /** Whoever changes the oil says so, or puts it off, whoever wrote the reminder. */
    public function complete(Authenticatable $user, AssetReminder $reminder): bool
    {
        return $this->may('update') && $this->reachable($user, $reminder);
    }
}
