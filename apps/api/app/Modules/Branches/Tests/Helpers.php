<?php

use App\Modules\Auth\Models\User;
use App\Modules\Branches\Actions\SaveBranch;
use App\Modules\Branches\Models\Branch;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A branch, made by the owner or the user. */
function companyBranch(Workspace $workspace, string $name = 'Downtown', array $data = [], ?User $by = null): Branch
{
    return Tenants::within($workspace, fn () => app(SaveBranch::class)->handle(null, ['name' => $name, ...$data])->refresh(), as: $by ?? $workspace->owner);
}
