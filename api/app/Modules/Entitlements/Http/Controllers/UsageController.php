<?php

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Support\PlanQuota;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class UsageController
{
    /** What the workspace used of each limit of its plan. */
    public function index(WorkspaceContext $context, PlanQuota $quota, WorkspaceEntitlements $entitlements): JsonResponse
    {
        $context->authorize('entitlements.view');
        $plan = $entitlements->plan();

        return new JsonResponse(['data' => $quota->usage(), 'meta' => ['plan' => ['key' => $plan->key, 'name' => $plan->name]]]);
    }
}
