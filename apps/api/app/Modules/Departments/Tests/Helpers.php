<?php

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Actions\SaveDepartment;
use App\Modules\Departments\Models\Department;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A department, made by the owner or the user. */
function companyDepartment(Workspace $workspace, string $name = 'Sales', ?Department $parent = null, ?User $by = null): Department
{
    return Tenants::within($workspace, fn () => app(SaveDepartment::class)->handle(null, ['name' => $name, 'parent_id' => $parent?->id])->refresh(), as: $by ?? $workspace->owner);
}
