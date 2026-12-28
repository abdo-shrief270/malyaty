<?php

namespace App\Modules\Reports\Widgets;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Reports\Support\Interval;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Trend;

/** `month_summary`: this month until today, beside the month before until the same day. */
final class MonthSummary implements WidgetSource
{
    public function __construct(private readonly ExchangeRates $rates, private readonly Trend $trend) {}

    public function data(): mixed
    {
        $period = Period::monthTo($this->rates->today());

        return [...$this->of($period), 'previous' => $this->of($period->monthBefore())];
    }

    /**
     * @return array<string, mixed>
     */
    private function of(Period $period): array
    {
        return ['period' => $period->toArray(), ...$this->trend->of($period, Interval::Month, new ReportFilters)['totals']];
    }
}
