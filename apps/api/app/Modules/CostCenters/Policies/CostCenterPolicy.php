<?php

namespace App\Modules\CostCenters\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** A member changes the cost centers they made, `cost_centers.manage` reaches every one. */
final class CostCenterPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'cost_centers';
    }
}
