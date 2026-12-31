<?php

use App\Modules\Auth\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\TimeTracking\Actions\SaveTimeEntry;
use App\Modules\TimeTracking\Models\TimeEntry;

require_once __DIR__.'/../../Projects/Tests/Helpers.php';

/** Time the owner or the user worked today, billable. */
function timeOf(Workspace $workspace, Project $project, int $minutes = 60, array $data = [], ?User $by = null): TimeEntry
{
    return Tenants::within($workspace, fn () => app(SaveTimeEntry::class)->handle(null, ['project_id' => $project->id, 'minutes' => $minutes, ...$data])->refresh(), as: $by ?? $workspace->owner);
}
