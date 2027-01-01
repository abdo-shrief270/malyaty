<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\CostCenterUsage;
use App\Modules\CostCenters\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Deletes a cost center that nothing points at. One with a history is archived instead. */
final class DeleteCostCenter
{
    public function __construct(private readonly CostCenterUsage $usage, private readonly ActivityLogger $activity) {}

    public function handle(CostCenter $costCenter): void
    {
        DB::transaction(function () use ($costCenter): void {
            // Waits for rows that are being recorded on it right now, and keeps new ones out (EntryCostCenters, LogBook).
            $costCenter = CostCenter::query()->lockForUpdate()->findOrFail($costCenter->id);
            if ($this->usage->isUsed($costCenter)) {
                throw Refused::conflict('cost_center_in_use');
            }

            $this->activity->record('cost_center.deleted', $costCenter, $costCenter->only(['type', 'name']));
            $costCenter->delete();
        });
    }
}
