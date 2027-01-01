<?php

namespace App\Modules\Budgets\Widgets;

use App\Modules\Budgets\Support\MonthStatus;
use App\Modules\Dashboard\Support\WidgetSource;

/** `BudgetsWidget` in the contract: the current month, and what is closest to its end. */
final class BudgetsWidget implements WidgetSource
{
    public function __construct(private readonly MonthStatus $status) {}

    public function data(): mixed
    {
        return $this->status->widget();
    }
}
