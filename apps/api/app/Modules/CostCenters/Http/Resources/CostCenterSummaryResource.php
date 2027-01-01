<?php

namespace App\Modules\CostCenters\Http\Resources;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Support\CostCenterSummary;
use App\Modules\CostCenters\Support\FuelUse;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Period;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `CostCenterSummary` in the contract: what Support\CostCenterSummary says, with what the screen shows beside it.
 *
 * @phpstan-import-type CategoryCost from CostCenterSummary
 *
 * @property-read array{cost_center_id: string, period: Period, cost: Money, months: int, average_per_month: Money|null, categories: list<CategoryCost>, fuel: FuelUse, cost_per_km: Money|null} $resource
 */
final class CostCenterSummaryResource extends JsonResource
{
    private const int FUEL_LOGS = 5;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $id = $this->resource['cost_center_id'];
        $fuel = $this->resource['fuel'];

        return [
            'cost_center' => CostCenterResource::one($id),
            'period' => $this->resource['period']->toArray(),
            'cost' => $this->resource['cost'],
            'months' => $this->resource['months'],
            'average_per_month' => $this->resource['average_per_month'],
            'categories' => array_map(fn (array $entry): array => [
                'category' => $entry['category']?->only(['id', 'name', 'icon', 'color']),
                'amount' => $entry['amount'],
            ], $this->resource['categories']),
            'fuel' => [
                'distance' => $fuel->distance,
                'per_100_km' => $fuel->per100Km(),
                'per_100_km_missing' => $fuel->missing(),
                'cost_per_km' => $this->resource['cost_per_km'],
                'cost_per_km_missing' => $fuel->costMissing(),
            ],
            'reminders' => AssetReminderResource::collection(AssetReminderResource::load(AssetReminder::query()->where('cost_center_id', $id)->where('status', AssetReminder::ACTIVE))->get()),
            'fuel_logs' => AssetLogResource::collection(AssetLog::query()->where('cost_center_id', $id)->whereNotNull('fuel_liters')->withExpense()
                ->orderByDesc('logged_on')->orderByDesc('id')->limit(self::FUEL_LOGS)->get()),
        ];
    }
}
