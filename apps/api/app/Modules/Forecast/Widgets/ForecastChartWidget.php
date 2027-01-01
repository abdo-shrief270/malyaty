<?php

namespace App\Modules\Forecast\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Forecast\Http\Requests\ShowForecastRequest;
use App\Modules\Forecast\Http\Resources\ForecastResource;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Curve;

/** `Forecast` in the contract, as `GET /forecast` answers it without parameters. */
final class ForecastChartWidget implements WidgetSource
{
    public function __construct(private readonly Ahead $ahead) {}

    public function data(): mixed
    {
        $outlook = $this->ahead->until($this->ahead->dayIn(ShowForecastRequest::DEFAULT_MONTHS));

        return ForecastResource::of($outlook, Curve::of($outlook, $outlook->counted()), null);
    }
}
