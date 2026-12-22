<?php

namespace App\Modules\Categories\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** Tags follow the same keys and the same rule as categories: own ones, or all of them with `categories.manage`. */
final class TagPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'categories';
    }
}
