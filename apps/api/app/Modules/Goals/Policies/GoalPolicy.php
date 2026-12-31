<?php

namespace App\Modules\Goals\Policies;

use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/** A member changes the goals they made, `goals.manage` reaches every one. Everybody who may make goals puts money aside for all of them. */
final class GoalPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'goals';
    }

    public function contribute(Authenticatable $user, Goal $goal): bool
    {
        return $this->may('create') && $this->reachable($user, $goal);
    }
}
