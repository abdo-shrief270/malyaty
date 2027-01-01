<?php

namespace App\Modules\Departments\Policies;

use App\Modules\Departments\Models\Department;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/** A member changes the departments they made, `departments.manage` reaches every one. */
final class DepartmentPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'departments';
    }

    /** Archiving one archives its parts, so it needs the right to change each of them. */
    public function archive(Authenticatable $user, Department $department): bool
    {
        return $this->update($user, $department) && ($this->may('manage') || ! $department->hasActivePartsOfOthers((string) $user->getAuthIdentifier()));
    }
}
