<?php

use App\Modules\Auth\Models\User;
use App\Modules\CostCenters\Actions\RecordAssetLog;
use App\Modules\CostCenters\Actions\SaveAssetReminder;
use App\Modules\CostCenters\Actions\SaveCostCenter;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A car, made by the owner or the user. */
function carOf(Workspace $workspace, array $data = [], ?User $by = null): CostCenter
{
    return Tenants::within($workspace, fn () => app(SaveCostCenter::class)->handle(null, ['type' => 'vehicle', 'name' => 'Nissan Sunny', ...$data])->refresh(), as: $by ?? $workspace->owner);
}

/** A log of today with 40 litres, unless the data says otherwise. */
function fuelLogOf(Workspace $workspace, CostCenter $car, array $data = [], ?User $by = null): AssetLog
{
    return Tenants::within($workspace, fn () => app(RecordAssetLog::class)->handle($car, ['fuel_liters' => '40', ...$data])->refresh(), as: $by ?? $workspace->owner);
}

/** A reminder that is due on a day far away, unless the data says otherwise. */
function reminderOf(Workspace $workspace, CostCenter $car, array $data = [], ?User $by = null): AssetReminder
{
    return Tenants::within($workspace, fn () => app(SaveAssetReminder::class)->handle($car, ['title' => 'Oil change', 'due_on' => '2150-01-01', ...$data])->refresh(), as: $by ?? $workspace->owner);
}
