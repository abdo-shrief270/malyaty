<?php

namespace App\Modules\Scheduled\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Scheduled\Models\ScheduledItem;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** A member changes what they made, `scheduled.manage` reaches every shared one, and a private one is its owner's alone. */
final class ScheduledItemPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'scheduled';
    }

    protected function owns(Authenticatable $user, Model $model): bool
    {
        // Whoever made it before the account was hidden.
        return $model instanceof ScheduledItem && $model->isPrivate()
            ? $model->owner_user_id === (string) $user->getAuthIdentifier()
            : parent::owns($user, $model);
    }
}
