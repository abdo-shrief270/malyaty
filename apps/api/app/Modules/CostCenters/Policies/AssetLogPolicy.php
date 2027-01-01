<?php

namespace App\Modules\CostCenters\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** Whoever may make cost centers writes logs on every one of them, and changes those they wrote. */
final class AssetLogPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'cost_centers';
    }
}
