<?php

namespace App\Modules\Kernel\Concerns;

use App\Modules\Kernel\Tenancy\CrossWorkspaceWrite;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceScope;
use Illuminate\Database\Eloquent\Model;

/**
 * For every model of a tenant table (CLAUDE.md rule 1): scopes reads to the bound workspace and fills
 * `workspace_id` on create. The table also needs its row-level security policy, see Database\TenantTable.
 *
 * @mixin Model
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope(new WorkspaceScope);

        static::creating(function (Model $model): void {
            $context = app(WorkspaceContext::class);
            $given = $model->getAttribute('workspace_id');

            if ($given === null) {
                $model->setAttribute('workspace_id', $context->requireId('Creating '.$model::class));
            } elseif (! $context->bypassing() && $given !== $context->id()) {
                throw new CrossWorkspaceWrite($model::class.' was about to be created in a workspace other than the bound one.');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('workspace_id')) {
                throw new CrossWorkspaceWrite($model::class.' cannot be moved to another workspace.');
            }
        });
    }
}
