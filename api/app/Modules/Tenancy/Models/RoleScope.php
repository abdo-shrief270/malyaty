<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Roles are the system roles, which have no workspace, plus the custom roles of the bound workspace. With no
 * workspace bound only the system roles are there.
 *
 * @implements Scope<Role>
 */
final class RoleScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(WorkspaceContext::class);
        if ($context->bypassing()) {
            return;
        }

        $column = $model->qualifyColumn('workspace_id');
        $workspaceId = $context->id();
        $builder->where(function (Builder $query) use ($column, $workspaceId): void {
            $query->whereNull($column);
            if ($workspaceId !== null) {
                $query->orWhere($column, $workspaceId);
            }
        });
    }
}
