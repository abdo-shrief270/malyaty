<?php

namespace App\Modules\Kernel\Policies;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The base for a module's policies (docs/01-architecture.md §3). It checks permission keys of the acting member,
 * never role names:
 *
 *     final class AccountPolicy extends ModulePolicy {
 *         protected function module(): string { return 'accounts'; }
 *     }
 *
 * `update` and `delete` reach the member's own rows; with `<module>.manage` they reach every row of the workspace.
 * A row another member keeps private is never reachable, whatever the role.
 */
abstract class ModulePolicy
{
    /** The module whose permission keys guard the model, e.g. `accounts`. */
    abstract protected function module(): string;

    /** The column naming the member who made the row. Null when rows of this model belong to nobody. */
    protected function ownerColumn(): ?string
    {
        return 'created_by';
    }

    public function viewAny(Authenticatable $user): bool
    {
        return $this->may('view');
    }

    public function view(Authenticatable $user, Model $model): bool
    {
        return $this->may('view') && $this->reachable($user, $model);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->may('create');
    }

    public function update(Authenticatable $user, Model $model): bool
    {
        return $this->may('update') && $this->reachable($user, $model) && ($this->may('manage') || $this->owns($user, $model));
    }

    public function delete(Authenticatable $user, Model $model): bool
    {
        return $this->may('delete') && $this->reachable($user, $model) && ($this->may('manage') || $this->owns($user, $model));
    }

    public function approve(Authenticatable $user, Model $model): bool
    {
        return $this->may('approve') && $this->reachable($user, $model);
    }

    public function export(Authenticatable $user): bool
    {
        return $this->may('export');
    }

    public function manage(Authenticatable $user): bool
    {
        return $this->may('manage');
    }

    protected function may(string $action): bool
    {
        return app(WorkspaceContext::class)->can($this->module().'.'.$action);
    }

    /** In the bound workspace and not somebody else's private row. */
    protected function reachable(Authenticatable $user, Model $model): bool
    {
        if ($model->getAttribute('workspace_id') !== app(WorkspaceContext::class)->id()) {
            return false;
        }

        return ! method_exists($model, 'isVisibleTo') || $model->isVisibleTo($user);
    }

    /**
     * A model without an owner column belongs to everybody who holds the permission. A row whose owner is unknown
     * (made by an import or a webhook, or its creator is gone) belongs to nobody: changing it needs `manage`.
     */
    protected function owns(Authenticatable $user, Model $model): bool
    {
        $column = $this->ownerColumn();
        if ($column === null) {
            return true;
        }

        return $model->getAttribute($column) === (string) $user->getAuthIdentifier();
    }
}
