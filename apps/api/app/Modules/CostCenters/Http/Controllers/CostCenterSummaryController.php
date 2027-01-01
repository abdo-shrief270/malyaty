<?php

namespace App\Modules\CostCenters\Http\Controllers;

use App\Modules\CostCenters\Http\Requests\SummaryRequest;
use App\Modules\CostCenters\Http\Resources\CostCenterSummaryResource;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\CostCenterSummary;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\Gate;

final class CostCenterSummaryController
{
    public function __invoke(SummaryRequest $request, string $id, CostCenterSummary $summary): CostCenterSummaryResource
    {
        $costCenter = CostCenter::query()->findOrFail($id);
        Gate::authorize('view', $costCenter);
        // It is about what was spent.
        Gate::authorize('viewAny', Transaction::class);

        return new CostCenterSummaryResource([...$summary->of($costCenter, $request->period()), 'cost_center_id' => $costCenter->id]);
    }
}
