<?php

namespace App\Modules\SharedExpenses\Policies;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * It is made of a transaction and dues, so every answer also needs the rights to those. One from a private account is its
 * owner's alone, whoever made it.
 */
final class SharedExpensePolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'shared_expenses';
    }

    public function viewAny(Authenticatable $user): bool
    {
        return parent::viewAny($user) && Gate::allows('viewAny', Transaction::class) && Gate::allows('viewAny', Due::class);
    }

    public function view(Authenticatable $user, Model $model): bool
    {
        return $this->viewAny($user) && $this->reachable($user, $model);
    }

    /** Without the transaction: that is a new one or one that is there. */
    public function create(Authenticatable $user): bool
    {
        return parent::create($user) && $this->viewAny($user) && Gate::allows('create', Due::class);
    }

    public function update(Authenticatable $user, Model $model): bool
    {
        return parent::update($user, $model) && $this->changesDues($user) && Gate::allows('create', Due::class) && $this->mayTransaction('update', $model);
    }

    public function delete(Authenticatable $user, Model $model): bool
    {
        return parent::delete($user, $model) && $this->changesDues($user) && $this->mayTransaction('update', $model);
    }

    /** Together with the expense. */
    public function cancel(Authenticatable $user, Model $model): bool
    {
        return parent::delete($user, $model) && $this->changesDues($user) && $this->mayTransaction('delete', $model);
    }

    protected function owns(Authenticatable $user, Model $model): bool
    {
        return $model instanceof SharedExpense && $model->isPrivate() ? $model->owner_user_id === (string) $user->getAuthIdentifier() : parent::owns($user, $model);
    }

    /** The dues belong to the split, whoever of its editors made them. */
    private function changesDues(Authenticatable $user): bool
    {
        return $this->viewAny($user) && app(WorkspaceContext::class)->can('dues.update');
    }

    private function mayTransaction(string $ability, Model $model): bool
    {
        return $model instanceof SharedExpense && Gate::allows($ability, $model->transaction);
    }
}
