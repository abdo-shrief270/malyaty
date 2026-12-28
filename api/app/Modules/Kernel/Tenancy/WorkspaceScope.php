<?php

namespace App\Modules\Kernel\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query on a tenant model to the bound workspace. With no workspace bound the query fails instead of
 * returning another tenant's rows or silently nothing.
 *
 * @implements Scope<Model>
 */
final class WorkspaceScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(WorkspaceContext::class);

        if ($context->bypassing()) {
            return;
        }

        $builder->where($model->qualifyColumn('workspace_id'), $context->requireId('Querying '.$model::class));
    }
}
