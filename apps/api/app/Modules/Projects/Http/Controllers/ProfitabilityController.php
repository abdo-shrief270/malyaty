<?php

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Http\Requests\ProfitabilityRequest;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\Profitability;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class ProfitabilityController
{
    public function __construct(private readonly Profitability $profitability) {}

    public function index(ProfitabilityRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Project::class);
        Gate::authorize('viewAny', Transaction::class);
        $projects = Project::query();
        if (($contactId = $request->contactId()) !== null) {
            $projects->where('contact_id', $contactId);
        }

        return new JsonResponse(['data' => $this->profitability->of($projects)]);
    }

    public function show(string $id): JsonResponse
    {
        $project = Project::query()->findOrFail($id);
        Gate::authorize('view', $project);
        Gate::authorize('viewAny', Transaction::class);

        return new JsonResponse(['data' => $this->profitability->of(Project::query()->whereKey($project->id))]);
    }
}
