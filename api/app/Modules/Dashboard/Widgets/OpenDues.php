<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Dashboard\Support\WidgetSource;

/** What is still owed in one direction, and how much of it is late: the totals that `GET /dues` has for the two. */
abstract class OpenDues implements WidgetSource
{
    public function __construct(private readonly DueTotals $totals, private readonly ExchangeRates $rates) {}

    abstract protected function direction(): string;

    public function data(): mixed
    {
        $open = Due::query()->where('direction', $this->direction())->outstanding();
        $late = (clone $open)->overdue($this->rates->today());
        $all = $this->totals->of($open);

        return [
            'remaining' => $all[$this->direction()]['remaining'],
            'late' => $this->totals->of($late)[$this->direction()]['remaining'],
            'late_count' => $late->count(),
            'is_converted' => $all['is_converted'],
            'unconverted_currencies' => $all['unconverted_currencies'],
        ];
    }
}
