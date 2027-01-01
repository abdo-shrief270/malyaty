<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Calendar\Http\Requests\ShowCalendarRequest;
use App\Modules\Calendar\Support\Days;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class CalendarController
{
    public function __invoke(ShowCalendarRequest $request, WorkspaceContext $context, Days $days): JsonResponse
    {
        $context->authorize('calendar.view');

        return new JsonResponse(['data' => $days->between($request->validated('from'), $request->validated('to'))]);
    }
}
