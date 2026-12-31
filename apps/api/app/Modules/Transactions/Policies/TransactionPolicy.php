<?php

namespace App\Modules\Transactions\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * A member changes and voids what they recorded, `transactions.manage` reaches every shared one, and a private one is its
 * owner's alone, whoever recorded it before the account was hidden. A transfer needs both sides: nobody changes one whose
 * other side they do not see.
 *
 * `delete` is also asked for voiding. What the status allows is a matter of Support\Abilities and the Actions, so that a
 * void transaction answers with a reason and not with 403.
 */
final class TransactionPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'transactions';
    }

    public function update(Authenticatable $user, Model $model): bool
    {
        return $this->allSides($user, $model, fn (Model $side) => parent::update($user, $side));
    }

    public function delete(Authenticatable $user, Model $model): bool
    {
        return $this->allSides($user, $model, fn (Model $side) => parent::delete($user, $side));
    }

    protected function owns(Authenticatable $user, Model $model): bool
    {
        if ($model instanceof Transaction && $model->isPrivate()) {
            return $model->owner_user_id === (string) $user->getAuthIdentifier();
        }

        return parent::owns($user, $model);
    }

    /**
     * @param  callable(Model): bool  $allows
     */
    private function allSides(Authenticatable $user, Model $model, callable $allows): bool
    {
        if (! $allows($model)) {
            return false;
        }
        if (! $model instanceof Transaction || ! $model->isTransfer()) {
            return true;
        }
        $other = $model->counterpartFor($user);

        return $other !== null && $allows($other);
    }
}
