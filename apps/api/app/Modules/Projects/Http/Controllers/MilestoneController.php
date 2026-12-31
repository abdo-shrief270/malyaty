<?php

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Actions\DeleteMilestone;
use App\Modules\Projects\Actions\MarkMilestoneDue;
use App\Modules\Projects\Actions\SaveMilestone;
use App\Modules\Projects\Actions\UndoMilestoneDue;
use App\Modules\Projects\Http\Requests\SaveMilestoneRequest;
use App\Modules\Projects\Http\Resources\MilestoneResource;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/** Whoever may change a project may do everything with its milestones. */
final class MilestoneController
{
    public function store(SaveMilestoneRequest $request, string $id, SaveMilestone $save): JsonResponse
    {
        $project = $this->project($id);

        return MilestoneResource::one($project, $save->handle($project, null, $request->fields()))->setStatusCode(201);
    }

    public function update(SaveMilestoneRequest $request, string $id, string $milestone, SaveMilestone $save): JsonResponse
    {
        [$project, $milestone] = $this->both($id, $milestone);

        return MilestoneResource::one($project, $save->handle($project, $milestone, $request->fields()));
    }

    public function destroy(string $id, string $milestone, DeleteMilestone $delete): Response
    {
        $delete->handle(...$this->both($id, $milestone));

        return response()->noContent();
    }

    public function due(string $id, string $milestone, MarkMilestoneDue $mark): JsonResponse
    {
        [$project, $milestone] = $this->both($id, $milestone);

        return MilestoneResource::one($project, $mark->handle($project, $milestone));
    }

    public function undo(string $id, string $milestone, UndoMilestoneDue $undo): JsonResponse
    {
        [$project, $milestone] = $this->both($id, $milestone);

        return MilestoneResource::one($project, $undo->handle($project, $milestone));
    }

    private function project(string $id): Project
    {
        $project = Project::query()->findOrFail($id);
        Gate::authorize('update', $project);

        return $project;
    }

    /**
     * @return array{Project, Milestone}
     */
    private function both(string $id, string $milestone): array
    {
        $project = $this->project($id);

        return [$project, $project->milestones()->findOrFail($milestone)];
    }
}
