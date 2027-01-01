<?php

namespace App\Modules\Budgets\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** A member changes the budgets they made, `budgets.manage` reaches every one. */
final class BudgetPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'budgets';
    }
}
