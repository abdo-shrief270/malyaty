<?php

namespace App\Modules\Dashboard\Http\Controllers;

use App\Modules\Dashboard\Http\Requests\ShowDashboardRequest;
use App\Modules\Dashboard\Support\DashboardWidgets;
use Illuminate\Http\JsonResponse;

final class DashboardController
{
    /** Open to every active member, like the capabilities it follows: each widget was checked there. */
    public function show(ShowDashboardRequest $request, DashboardWidgets $widgets): JsonResponse
    {
        return new JsonResponse(['widgets' => $widgets->of($request->widgetKeys())]);
    }
}
