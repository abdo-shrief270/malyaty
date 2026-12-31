<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\ProjectUsage;
use App\Modules\Projects\Support\Refused;
use Illuminate\Support\Facades\DB;

/** Deletes a project that nothing points at. One that was worked on becomes `done` or `cancelled` instead. */
final class DeleteProject
{
    public function __construct(private readonly ProjectUsage $usage, private readonly ActivityLogger $activity) {}

    public function handle(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            // Waits for rows that are being recorded on it right now, and keeps new ones out (EntryProjects, MilestoneBilling).
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            if ($this->usage->isUsed($project)) {
                throw Refused::conflict('project_in_use');
            }

            $this->activity->record('project.deleted', $project, $project->only(['name', 'contact_id']));
            $project->delete();
        });
    }
}
