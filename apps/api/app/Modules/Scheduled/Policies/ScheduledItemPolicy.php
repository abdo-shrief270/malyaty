<?php

namespace App\Modules\Scheduled\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** A member changes what they made, `scheduled.manage` reaches every shared one, and a private one is its owner's alone. */
final class ScheduledItemPolicy extends ModulePolicy
{
    /** What it plans is recorded as a transaction, so nobody records one this way who could not do it by hand. */
    public function create(Authenticatable $user): bool
    {
        return parent::create($user) && Gate::forUser($user)->allows('create', Transaction::class);
    }

    public function update(Authenticatable $user, Model $model): bool
    {
        return parent::update($user, $model) && Gate::forUser($user)->allows('create', Transaction::class);
    }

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
