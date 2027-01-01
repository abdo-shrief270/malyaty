<?php

namespace App\Modules\Goals\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Whoever may put something in takes out what they put in themselves; `goals.manage` reaches everything. */
final class GoalContributionPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'goals';
    }

    public function delete(Authenticatable $user, Model $model): bool
    {
        return $this->reachable($user, $model) && ($this->may('manage') || ($this->may('create') && $this->owns($user, $model)));
    }
}
