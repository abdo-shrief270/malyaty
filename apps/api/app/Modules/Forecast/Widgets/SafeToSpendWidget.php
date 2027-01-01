<?php

namespace App\Modules\Forecast\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Forecast\Support\SafeToSpend;

/** `SafeToSpend` in the contract. */
final class SafeToSpendWidget implements WidgetSource
{
    public function __construct(private readonly SafeToSpend $safeToSpend) {}

    public function data(): mixed
    {
        return $this->safeToSpend->of();
    }
}
