<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\DeletePlan;
use App\Modules\Admin\Actions\SavePlan;
use App\Modules\Admin\Http\Requests\StorePlanRequest;
use App\Modules\Admin\Http\Requests\UpdatePlanRequest;
use App\Modules\Admin\Http\Resources\AdminPlanResource;
use App\Modules\Admin\Support\PlanCatalog;
use App\Modules\Admin\Support\WorkspaceFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PlanController
{
    public function __construct(private readonly WorkspaceFacts $facts) {}

    /** The default plan first, then by name. A handful of rows, so it is not paged. */
    public function index(Request $request): JsonResponse
    {
        $workspaces = $this->facts->workspacesPerPlan();
        $plans = Plan::query()->orderByDesc('is_default')->orderBy('name')->orderBy('id')->get();

        return new JsonResponse(['data' => $plans
            ->map(fn (Plan $plan) => (new AdminPlanResource($plan, $workspaces[$plan->id] ?? 0))->resolve($request))
            ->all()]);
    }

    public function store(StorePlanRequest $request, SavePlan $save): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->resource($save->handle($admin, null, $request->plan()))->response()->setStatusCode(201);
    }

    public function show(string $id): AdminPlanResource
    {
        return $this->resource(Plan::query()->findOrFail($id));
    }

    public function update(UpdatePlanRequest $request, string $id, SavePlan $save): AdminPlanResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->resource($save->handle($admin, Plan::query()->findOrFail($id), $request->plan()));
    }

    public function destroy(Request $request, string $id, DeletePlan $delete): Response
    {
        /** @var User $admin */
        $admin = $request->user();
        $delete->handle($admin, Plan::query()->findOrFail($id));

        return response()->noContent();
    }

    /** What a plan can be made of, for the form. */
    public function options(PlanCatalog $catalog): JsonResponse
    {
        return new JsonResponse(['data' => ['metrics' => $catalog->metrics(), 'modules' => $catalog->modules()]]);
    }

    private function resource(Plan $plan): AdminPlanResource
    {
        return new AdminPlanResource($plan, $this->facts->workspacesPerPlan()[$plan->id] ?? 0);
    }
}
