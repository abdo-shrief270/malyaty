<?php

namespace App\Modules\Planning\Http\Controllers;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Planning\Debts\DebtPlan;
use App\Modules\Planning\Http\Requests\ShowDebtPlanRequest;
use Illuminate\Http\JsonResponse;

final class DebtPlanController
{
    public function __invoke(ShowDebtPlanRequest $request, WorkspaceContext $context, DebtPlan $plan): JsonResponse
    {
        $context->authorize('planning.view');

        return new JsonResponse(['data' => $plan->of((string) $request->validated('method', DebtPlan::AVALANCHE), (int) $request->validated('extra', 0))]);
    }
}
