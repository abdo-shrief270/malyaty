<?php

namespace App\Modules\Goals\Http\Controllers;

use App\Modules\Goals\Actions\AddContribution;
use App\Modules\Goals\Actions\RemoveContribution;
use App\Modules\Goals\Http\Requests\AddContributionRequest;
use App\Modules\Goals\Http\Resources\GoalContributionResource;
use App\Modules\Goals\Http\Resources\GoalResource;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class GoalContributionController
{
    public function index(Request $request, string $id): JsonResponse
    {
        Gate::authorize('viewAny', Goal::class);
        $goal = Goal::query()->findOrFail($id);

        return CursorPage::respond(GoalContributionResource::load($goal->contributions()->getQuery())->orderByDesc('contributed_on'), $request, GoalContributionResource::class);
    }

    public function store(AddContributionRequest $request, string $id, AddContribution $add): JsonResponse
    {
        $goal = Goal::query()->findOrFail($id);
        Gate::authorize('contribute', $goal);
        $contribution = $add->handle($goal, $request->contribution());

        return new GoalContributionResource(GoalContributionResource::load(GoalContribution::query())->findOrFail($contribution->id))
            ->additional(['meta' => ['goal' => GoalResource::one($id)]])->response()->setStatusCode(201);
    }

    public function destroy(string $id, string $contribution, RemoveContribution $remove): Response
    {
        $found = GoalContribution::query()->where('goal_id', $id)->whereHas('goal')->findOrFail($contribution);
        Gate::authorize('delete', $found);
        $remove->handle($found);

        return response()->noContent();
    }
}
