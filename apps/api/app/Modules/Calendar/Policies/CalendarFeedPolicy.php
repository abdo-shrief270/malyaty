<?php

namespace App\Modules\Calendar\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Everybody has their own, and no permission reaches those of somebody else. */
final class CalendarFeedPolicy extends ModulePolicy
{
    /** Who can read with it can take it back, also when the role has lost the rest. */
    public function delete(Authenticatable $user, Model $model): bool
    {
        return $this->view($user, $model);
    }

    protected function module(): string
    {
        return 'calendar';
    }

    protected function ownerColumn(): string
    {
        return 'user_id';
    }
}
