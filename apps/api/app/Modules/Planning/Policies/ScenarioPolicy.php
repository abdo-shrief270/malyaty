<?php

namespace App\Modules\Planning\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** Everybody has their own, and there is no permission that reaches those of somebody else. */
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
}
