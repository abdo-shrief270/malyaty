<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Http\Requests\ByCategoryRequest;
use App\Modules\Reports\Http\Requests\CashFlowRequest;
use App\Modules\Reports\Http\Requests\TrendRequest;
use App\Modules\Reports\Support\ByCategory;
use App\Modules\Reports\Support\CashFlow;
use App\Modules\Reports\Support\ResolveFilters;
use App\Modules\Reports\Support\Trend;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;

final class ReportController
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly ResolveFilters $resolve) {}

    public function byCategory(ByCategoryRequest $request, ByCategory $report): JsonResponse
    {
        $this->context->authorize('reports.view');
        $period = $request->period();
        $filters = $this->resolve->handle($request->ids(), $request->type());
        $type = $filters->type ?? Transaction::EXPENSE;
        $filters = $filters->ofType($type);
        $previous = $period->previous($this->rates->today());

        return new JsonResponse(['data' => [
            'period' => $period->toArray(),
            'type' => $type,
            'previous' => [...$previous->toArray(), 'total' => $report->total($previous, $filters)],
            ...$report->of($period, $filters),
        ]]);
    }

    public function trend(TrendRequest $request, Trend $report): JsonResponse
    {
        $this->context->authorize('reports.view');
        $period = $request->period();
        $filters = $this->resolve->handle($request->ids(), $request->type());

        return new JsonResponse(['data' => [
            'period' => $period->toArray(),
            'interval' => $request->by()->value,
            ...$report->of($period, $request->by(), $filters),
        ]]);
    }

    public function cashFlow(CashFlowRequest $request, CashFlow $report): JsonResponse
    {
        $this->context->authorize('reports.view');
        $period = $request->period();
        $filters = $this->resolve->handle($request->ids());

        return new JsonResponse(['data' => [
            'period' => $period->toArray(),
            'interval' => $request->by()->value,
            ...$report->of($period, $request->by(), $filters->accountId),
        ]]);
    }
}
