<?php

namespace App\Modules\Reports\Widgets;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Reports\Support\ByCategory;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Arr;

/** `top_categories`: the five biggest expenses of this month until today, and all the others in one number. */
final class TopCategories implements WidgetSource
{
    private const int SHOWN = 5;

    public function __construct(private readonly ExchangeRates $rates, private readonly ByCategory $byCategory, private readonly Sums $sums) {}

    public function data(): mixed
    {
        $period = Period::monthTo($this->rates->today());
        ['total' => $total, 'categories' => $entries] = $this->byCategory->of($period, new ReportFilters(Transaction::EXPENSE));

        $rest = array_slice($entries, self::SHOWN);
        $amount = Sums::add(array_map(fn (array $entry): string => (string) $entry['amount']->amount, $rest));

        return [
            'period' => $period->toArray(),
            'total' => $total,
            'categories' => array_map(fn (array $entry): array => Arr::only($entry, ['category', 'amount', 'share']), array_slice($entries, 0, self::SHOWN)),
            'rest' => $rest === [] ? null : ['count' => count($rest), 'amount' => $this->sums->money($amount), 'share' => Sums::share($amount, (string) $total->amount)],
        ];
    }
}
