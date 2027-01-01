<?php

namespace App\Modules\CostCenters\Widgets;

use App\Modules\CostCenters\Http\Resources\AssetReminderResource;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Dashboard\Support\WidgetSource;

/** `AssetRemindersWidget` in the contract: what comes next, over all cost centers that are in use. */
final class AssetReminders implements WidgetSource
{
    private const int SHOWN = 5;

    public function __construct(private readonly ExchangeRates $rates) {}

    public function data(): mixed
    {
        $open = AssetReminder::query()->where('status', AssetReminder::ACTIVE)->awake($this->rates->today())
            ->whereIn('cost_center_id', CostCenter::query()->select('id')->where('is_archived', false));

        return ['reminders' => AssetReminderResource::collection(AssetReminderResource::load($open->clone())->limit(self::SHOWN)->get()), 'count' => $open->count()];
    }
}
