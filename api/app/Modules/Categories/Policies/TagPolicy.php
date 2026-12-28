<?php

namespace App\Modules\Categories\Policies;

use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Tags follow the same keys and the same rule as categories: own ones, or all of them with `categories.manage`. */
final class TagPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'categories';
    }

    /**
     * A tag in use belongs to everybody who uses it: deleting takes it off their entries.
     *
     * @param  Tag  $model
     */
    public function delete(Authenticatable $user, Model $model): bool
    {
        return parent::delete($user, $model) && ($this->may('manage') || ! $model->isUsed());
    }
}
