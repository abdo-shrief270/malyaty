<?php

namespace App\Modules\Planning\Http\Resources;

use App\Modules\Forecast\Http\Resources\ForecastResource;
use App\Modules\Forecast\Support\Curve;
use App\Modules\Forecast\Support\Sum;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Planning\Support\WhatIf;
use Illuminate\Support\Facades\Gate;

/** `Scenario` and the forecast of one in the contract. */
final class ScenarioResource
{
    /**
     * @param  array<string, string>  $seen  the titles of the items the member sees, by id
     * @param  array<string, mixed>|null  $outcome
     * @return array<string, mixed>
     */
    public static function of(Scenario $scenario, array $seen, ?array $outcome = null): array
    {
        $ids = array_values(array_filter($scenario->itemIds(), fn (string $id) => isset($seen[$id])));

        return [
            'id' => $scenario->id,
            'name' => $scenario->name,
            'adjustments' => $scenario->adjustments,
            'items' => array_map(fn (string $id) => ['id' => $id, 'title' => $seen[$id]], $ids),
            'outcome' => $outcome,
            'can' => ['update' => Gate::allows('update', $scenario), 'delete' => Gate::allows('delete', $scenario)],
            'created_at' => $scenario->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array{curve: Curve, ignored: list<array{index: int, reason: string}>}  $changed
     * @return array<string, mixed>
     */
    public static function outcome(WhatIf $whatIf, array $changed): array
    {
        return [
            'lowest' => ForecastResource::lowest($whatIf->outlook, $changed['curve']),
            'difference' => self::difference($whatIf, $changed['curve']),
            'ignored' => $changed['ignored'],
        ];
    }

    /**
     * @param  array{curve: Curve, ignored: list<array{index: int, reason: string}>}  $changed
     * @return array<string, mixed>
     */
    public static function forecast(WhatIf $whatIf, array $changed): array
    {
        $outlook = $whatIf->outlook;

        return [
            'from' => $outlook->today,
            'to' => $outlook->until,
            'points' => array_map(
                fn (string $on, int $balance) => ['on' => $on, 'balance' => $outlook->money($balance), 'with_changes' => $outlook->money($changed['curve']->points[$on])],
                array_keys($whatIf->plain->points),
                $whatIf->plain->points,
            ),
            'lowest' => ForecastResource::lowest($outlook, $whatIf->plain),
            'lowest_with_changes' => ForecastResource::lowest($outlook, $changed['curve']),
            'difference' => self::difference($whatIf, $changed['curve']),
            'everyday' => ForecastResource::everyday($outlook, $whatIf->everyday),
            'ignored' => $changed['ignored'],
            'missing_currencies' => $outlook->missingCurrencies,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function difference(WhatIf $whatIf, Curve $curve): array
    {
        return [
            'lowest' => $whatIf->outlook->money(Sum::of($curve->lowest(), -$whatIf->plain->lowest())),
            'end' => $whatIf->outlook->money(Sum::of($curve->end(), -$whatIf->plain->end())),
        ];
    }
}
