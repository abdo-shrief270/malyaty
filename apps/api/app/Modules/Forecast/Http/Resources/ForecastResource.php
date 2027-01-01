<?php

namespace App\Modules\Forecast\Http\Resources;

use App\Modules\Forecast\Support\Curve;
use App\Modules\Forecast\Support\Outlook;

/** `Forecast`, `ForecastLowest` and `ForecastEveryday` in the contract. */
final class ForecastResource
{
    /**
     * @param  array{per_day: int, from: string, to: string}|null  $everyday
     * @return array<string, mixed>
     */
    public static function of(Outlook $outlook, Curve $curve, ?array $everyday): array
    {
        return [
            'from' => $outlook->today,
            'to' => $outlook->until,
            'in_accounts' => $outlook->money($outlook->inAccounts),
            'points' => array_map(fn (string $on, int $balance) => ['on' => $on, 'balance' => $outlook->money($balance)], array_keys($curve->points), $curve->points),
            'lowest' => self::lowest($outlook, $curve),
            'months' => array_map(fn (string $month, array $sums) => [
                'month' => $month,
                'money_in' => $outlook->money($sums['in']),
                'money_out' => $outlook->money($sums['out']),
                'everyday' => $outlook->money($sums['everyday']),
                'balance' => $outlook->money($sums['balance']),
            ], array_keys($curve->months), $curve->months),
            'everyday' => self::everyday($outlook, $everyday),
            'missing_currencies' => $outlook->missingCurrencies,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function lowest(Outlook $outlook, Curve $curve): array
    {
        return [
            'on' => $curve->lowestOn,
            'balance' => $outlook->money($curve->lowest()),
            'next_income' => $curve->nextIncome === null ? null : ['on' => $curve->nextIncome->on($outlook->today), 'title' => $curve->nextIncome->title],
        ];
    }

    /**
     * @param  array{per_day: int, from: string, to: string}|null  $everyday
     * @return array<string, mixed>|null
     */
    public static function everyday(Outlook $outlook, ?array $everyday): ?array
    {
        return $everyday === null ? null : [...$everyday, 'per_day' => $outlook->money($everyday['per_day'])];
    }
}
