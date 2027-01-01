<?php

namespace App\Modules\CostCenters\Support;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Transactions\Models\TransactionLine;
use Closure;

/**
 * Who uses a cost center. One in use cannot be deleted. This module does not know the tables of those above it, so a module
 * that stores a `cost_center_id` registers a check in its service provider:
 *
 *     $this->app->make(CostCenterUsage::class)->register('budgets',
 *         fn (string $id): bool => Budget::query()->where('scope_type', 'cost_center')->where('scope_id', $id)->exists());
 *
 * It must: a cost center is soft-deleted, so a foreign key alone stops nothing. The checks run with the workspace bound, inside
 * the transaction that holds the row, and count every row, also the private ones: the answer to the client says only that it is
 * in use.
 */
final class CostCenterUsage
{
    /** @var array<string, Closure(string): bool> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(string): bool  $isUsed  gets the id of the cost center
     */
    public function register(string $module, Closure $isUsed): void
    {
        $this->checks[$module] = $isUsed;
    }

    public function isUsed(CostCenter $costCenter): bool
    {
        return TransactionLine::query()->where('cost_center_id', $costCenter->id)->exists()
            || AssetLog::query()->where('cost_center_id', $costCenter->id)->exists()
            || AssetReminder::query()->where('cost_center_id', $costCenter->id)->exists()
            || array_any($this->checks, fn (Closure $isUsed): bool => $isUsed($costCenter->id));
    }
}
