<?php

namespace App\Modules\TimeTracking\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

final class TimeEntryPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'time_tracking';
    }

    protected function ownerColumn(): string
    {
        return 'user_id';
    }
}
