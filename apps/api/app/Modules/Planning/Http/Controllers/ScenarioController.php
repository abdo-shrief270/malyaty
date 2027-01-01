<?php

namespace App\Modules\Planning\Http\Controllers;

use App\Modules\Forecast\Http\Requests\ShowForecastRequest;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Planning\Actions\DeleteScenario;
use App\Modules\Planning\Actions\SaveScenario;
use App\Modules\Planning\Http\Requests\PreviewScenarioRequest;
use App\Modules\Planning\Http\Requests\SaveScenarioRequest;
use App\Modules\Planning\Http\Resources\ScenarioResource;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Planning\Support\SeenItems;
use App\Modules\Planning\Support\WhatIf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ScenarioController
{
    public function __construct(private readonly WorkspaceContext $context, private readonly SeenItems $items) {}

    public function index(ShowForecastRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Scenario::class);
        $scenarios = Scenario::query()->visibleTo((string) $this->context->userId())->orderByDesc('id')->get();
        if ($scenarios->isEmpty()) {
            return new JsonResponse(['data' => []]);
        }
        $seen = $this->items->titles(array_merge(...$scenarios->map(fn (Scenario $scenario) => $scenario->itemIds())->all()));
        $whatIf = WhatIf::of($request->months(), $request->withEveryday());

        return new JsonResponse(['data' => $scenarios->map(
            fn (Scenario $scenario) => ScenarioResource::of($scenario, $seen, ScenarioResource::outcome($whatIf, $whatIf->with($scenario->adjustments, $seen))),
        )->all()]);
    }

    public function store(SaveScenarioRequest $request, SaveScenario $save): JsonResponse
    {
        Gate::authorize('create', Scenario::class);

        return $this->answer($save->handle(null, $request->fields()), 201);
    }

    public function show(string $id): JsonResponse
    {
        $scenario = $this->scenario($id);
        Gate::authorize('view', $scenario);

        return $this->answer($scenario);
    }

    public function update(SaveScenarioRequest $request, string $id, SaveScenario $save): JsonResponse
    {
        $scenario = $this->scenario($id);
        Gate::authorize('update', $scenario);

        return $this->answer($save->handle($scenario, $request->fields()));
    }

    public function destroy(string $id, DeleteScenario $delete): Response
    {
        $scenario = $this->scenario($id);
        Gate::authorize('delete', $scenario);
        $delete->handle($scenario);

        return response()->noContent();
    }

    public function forecast(ShowForecastRequest $request, string $id): JsonResponse
    {
        $scenario = $this->scenario($id);
        Gate::authorize('view', $scenario);
        $whatIf = WhatIf::of($request->months(), $request->withEveryday());

        return new JsonResponse(['data' => ScenarioResource::forecast($whatIf, $whatIf->with($scenario->adjustments))]);
    }

    public function preview(PreviewScenarioRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Scenario::class);
        $whatIf = WhatIf::of($request->months(), $request->withEveryday());

        return new JsonResponse(['data' => ScenarioResource::forecast($whatIf, $whatIf->with($request->adjustments()))]);
    }

    private function answer(Scenario $scenario, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => ScenarioResource::of($scenario, $this->items->titles($scenario->itemIds()))], $status);
    }

    /** Somebody else's is not there: 404, as for an id that does not exist. */
    private function scenario(string $id): Scenario
    {
        return Scenario::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
