<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Http\Requests\CustomReportRequest;
use App\Modules\Reports\Support\CustomReport;
use App\Modules\Reports\Support\ReportGroup;
use App\Modules\Reports\Support\ReportGroups;
use Illuminate\Http\JsonResponse;

final class CustomReportController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function groups(ReportGroups $groups): JsonResponse
    {
        $this->context->authorize('reports.view');

        return new JsonResponse(['data' => array_map(fn (ReportGroup $group): array => ['key' => $group->key, 'name' => __($group->name)], $groups->offered())]);
    }

    public function show(CustomReportRequest $request, CustomReport $report): JsonResponse
    {
        $this->context->authorize('reports.view');

        return new JsonResponse(['data' => $report->of($request->question())]);
    }
}
