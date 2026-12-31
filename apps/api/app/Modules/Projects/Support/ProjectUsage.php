<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Transactions\Models\TransactionLine;
use Closure;

/**
 * Who uses a project. One in use cannot be deleted, and one that is billed keeps its client and currency. This module does not
 * know the tables of those above it, so a module that stores a `project_id` registers a check in its service provider:
 *
 *     $this->app->make(ProjectUsage::class)->register('time_tracking',
 *         fn (string $projectId): bool => TimeEntry::query()->where('project_id', $projectId)->exists());
 *
 * It must: a project is soft-deleted, so a foreign key alone stops nothing. The checks run with the workspace bound, inside the
 * transaction that holds the row of the project, and count every row, also the private ones: the answer to the client says only
 * that the project is in use.
 */
final class ProjectUsage
{
    /** @var array<string, array{Closure(string): bool, bool}> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(string): bool  $isUsed  gets the project's id
     * @param  bool  $isBilling  those records are made of the client and the currency of the project
     */
    public function register(string $module, Closure $isUsed, bool $isBilling = false): void
    {
        $this->checks[$module] = [$isUsed, $isBilling];
    }

    public function isUsed(Project $project): bool
    {
        // The lines and the cancelled dues are its history.
        return TransactionLine::query()->where('project_id', $project->id)->exists()
            || Due::query()->where('project_id', $project->id)->exists()
            || $this->isBilled($project)
            || array_any($this->checks, fn (array $check): bool => $check[0]($project->id));
    }

    public function isBilled(Project $project): bool
    {
        return Milestone::query()->where('project_id', $project->id)->where('status', '<>', Milestone::PLANNED)->exists()
            || array_any($this->checks, fn (array $check): bool => $check[1] && $check[0]($project->id));
    }
}
