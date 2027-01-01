<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Adds a cost center or changes one, archives it and brings it back. Its records stay as they are. */
final class SaveCostCenter
{
    public function __construct(private readonly LogBook $book, private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  CostCenter|null  $costCenter  null for a new one, which needs `type` and `name`
     * @param  array{type?: string, name?: string, plate?: string|null, model?: string|null, is_archived?: bool}  $data  only what changes
     */
    public function handle(?CostCenter $costCenter, array $data): CostCenter
    {
        return DB::transaction(function () use ($costCenter, $data): CostCenter {
            $costCenter = $costCenter === null ? new CostCenter(['created_by' => $this->context->userId()]) : $this->book->takeTurn($costCenter->id);
            $costCenter->fill($data);
            $isNew = ! $costCenter->exists;
            $changes = ActivityLogger::changes($costCenter);
            if ($isNew || $changes !== []) {
                $costCenter->save();
                $this->activity->record($isNew ? 'cost_center.created' : 'cost_center.updated', $costCenter, $isNew ? $costCenter->only(['type', 'name', 'plate', 'model']) : $changes);
            }

            return $costCenter;
        });
    }
}
