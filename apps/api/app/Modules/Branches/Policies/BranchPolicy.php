<?php

namespace App\Modules\Branches\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** A member changes the branches they made, `branches.manage` reaches every one. */
final class BranchPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'branches';
    }
}
