<?php

namespace App\Modules\Goals\Http\Controllers;

use App\Modules\Goals\Actions\DeleteGoal;
use App\Modules\Goals\Actions\SaveGoal;
use App\Modules\Goals\Http\Requests\ListGoalsRequest;
use App\Modules\Goals\Http\Requests\SaveGoalRequest;
use App\Modules\Goals\Http\Resources\GoalResource;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class GoalController
{
    public function index(ListGoalsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Goal::class);

        return CursorPage::respond(GoalResource::load($request->goals())->orderBy('sort_key'), $request, GoalResource::class);
    }

    public function show(string $id): GoalResource
    {
        return GoalResource::one($this->goal($id, 'view')->id);
    }

    public function store(SaveGoalRequest $request, SaveGoal $save): JsonResponse
    {
        Gate::authorize('create', Goal::class);

        return GoalResource::one($save->handle(null, $request->fields())->id)->response()->setStatusCode(201);
    }

    public function update(SaveGoalRequest $request, string $id, SaveGoal $save): GoalResource
    {
        return GoalResource::one($save->handle($this->goal($id, 'update'), $request->fields())->id);
    }

    public function destroy(string $id, DeleteGoal $delete): Response
    {
        $delete->handle($this->goal($id, 'delete'));

        return response()->noContent();
    }

    private function goal(string $id, string $ability): Goal
    {
        $goal = Goal::query()->findOrFail($id);
        Gate::authorize($ability, $goal);

        return $goal;
    }
}
