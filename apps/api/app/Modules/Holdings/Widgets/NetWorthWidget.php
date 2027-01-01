<?php

namespace App\Modules\Holdings\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Holdings\Support\NetWorth;
use App\Modules\Holdings\Support\Position;

/** `NetWorthWidget` in the contract: today, against a year ago, and the months between. */
final class NetWorthWidget implements WidgetSource
{
    public function __construct(private readonly NetWorth $netWorth) {}

    public function data(): mixed
    {
        $positions = $this->netWorth->months(12);
        /** @var Position $today */
        $today = array_last($positions);
        ['net' => $net, 'assets' => $assets, 'liabilities' => $liabilities] = $today->point();

        return [
            'net' => $net, 'assets' => $assets, 'liabilities' => $liabilities,
            'change' => $this->netWorth->change($positions),
            'points' => array_map(fn (Position $position): array => $position->point(), $positions),
            'missing_currencies' => NetWorth::missing($positions),
            'without_price' => NetWorth::withoutPrice($positions),
        ];
    }
}
