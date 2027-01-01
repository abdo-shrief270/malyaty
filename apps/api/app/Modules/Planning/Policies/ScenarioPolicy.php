<?php

namespace App\Modules\Planning\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * Everybody has their own, and there is no permission that reaches those of somebody else. An answer is the forecast with changes, so it takes what that takes.
 * Deleting tells nothing.
 */
final class ScenarioPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'planning';
    }

    protected function ownerColumn(): string
    {
        return 'user_id';
    }

    protected function may(string $action): bool
    {
        $context = app(WorkspaceContext::class);

        return parent::may($action) && ($action === 'delete' || ($context->can('forecast.view') && $context->can('accounts.view')));
    }
}
