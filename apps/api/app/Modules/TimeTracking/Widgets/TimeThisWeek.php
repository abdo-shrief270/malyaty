<?php

namespace App\Modules\TimeTracking\Widgets;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Reports\Support\Interval;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Support\TimeTotals;
use Carbon\CarbonImmutable;

/** `TimeWeekWidget` in the contract. */
final class TimeThisWeek implements WidgetSource
{
    public function __construct(private readonly ExchangeRates $rates, private readonly BillableWork $work) {}

    public function data(): mixed
    {
        $today = $this->rates->today();
        $from = Interval::Week->startOf(CarbonImmutable::parse($today))->toDateString();

        return [
            'from' => $from,
            'to' => $today,
            'minutes' => (int) TimeEntry::query()->whereBetween('worked_on', [$from, $today])->sum('minutes'),
            'not_invoiced_minutes' => array_sum(TimeTotals::notInvoiced(TimeEntry::query(), $this->work)),
        ];
    }
}
