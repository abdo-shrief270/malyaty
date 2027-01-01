<?php

namespace App\Modules\Departments\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** A member changes the departments they made, `departments.manage` reaches every one. */
final class DepartmentPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'departments';
    }
}
