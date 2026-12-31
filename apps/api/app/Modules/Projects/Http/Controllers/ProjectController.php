<?php

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Projects\Actions\DeleteProject;
use App\Modules\Projects\Actions\SaveProject;
use App\Modules\Projects\Actions\SwitchOnTimeTracking;
use App\Modules\Projects\Http\Requests\ListProjectsRequest;
use App\Modules\Projects\Http\Requests\SaveProjectRequest;
use App\Modules\Projects\Http\Resources\ProjectResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\ProjectNumbers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ProjectController
{
    public function index(ListProjectsRequest $request, ProjectNumbers $numbers): JsonResponse
    {
        Gate::authorize('viewAny', Project::class);

        return CursorPage::respond(tap($request->projects()->with('contact'), $numbers->with(...)), $request, ProjectResource::class);
    }

    public function show(string $id): ProjectResource
    {
        $project = Project::query()->findOrFail($id);
        Gate::authorize('view', $project);

        return ProjectResource::one($project);
    }

    public function store(SaveProjectRequest $request, SaveProject $save, SwitchOnTimeTracking $switchOn): JsonResponse
    {
        Gate::authorize('create', Project::class);
        $project = $save->handle(null, $request->fields());

        return $this->saved($project, $switchOn->handle($project))->response()->setStatusCode(201);
    }

    public function update(SaveProjectRequest $request, string $id, SaveProject $save, SwitchOnTimeTracking $switchOn): ProjectResource
    {
        $project = Project::query()->findOrFail($id);
        Gate::authorize('update', $project);
        $project = $save->handle($project, $request->fields());

        return $this->saved($project, $switchOn->handle($project));
    }

    public function destroy(string $id, DeleteProject $delete): Response
    {
        $project = Project::query()->findOrFail($id);
        Gate::authorize('delete', $project);
        $delete->handle($project);

        return response()->noContent();
    }

    /**
     * @param  list<string>  $switchedOn
     */
    private function saved(Project $project, array $switchedOn): ProjectResource
    {
        return ProjectResource::one($project->refresh())->additional(['meta' => ['modules_enabled' => $switchedOn]]);
    }
}
