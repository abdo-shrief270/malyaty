<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;

/** What Claude reads of the forecast. It may not compare, so what is below zero says so here. */
final class AheadView
{
    /** As on the page, so that both show the same. */
    private const int MONTHS = 3;

    private const int MOST_MONTHS = 12;

    /** Every answer stands on the balances. */
    public static function mayRead(WorkspaceContext $context): bool
    {
        return $context->can('forecast.view') && $context->can('accounts.view');
    }

    /**
     * How many months to look, so that this day is among them.
     *
     * @param  bool  $isStart  something begins that day, so the month after it matters too
     * @param  bool  $orAll  as far as it goes when the day is further away
     *
     * @throws Refusal
     */
    public static function months(ToolInput $input, ?string $day, bool $isStart = false, bool $orAll = false): int
    {
        $needed = $day === null ? 1 : self::monthsUntil($day, $orAll);
        $wanted = $input->has('months') ? (int) $input->text('months') : max(self::MONTHS, $needed + ($isStart ? 1 : 0));

        return min(max($wanted, $needed), self::MOST_MONTHS);
    }

    private static function monthsUntil(string $day, bool $orAll): int
    {
        $today = CarbonImmutable::parse(app(ExchangeRates::class)->today(), 'UTC');
        $until = '';
        for ($months = 1; $months <= self::MOST_MONTHS; $months++) {
            if ($day <= ($until = $today->addMonthsNoOverflow($months)->toDateString())) {
                return $months;
            }
        }

        return $orAll ? self::MOST_MONTHS : throw Refusal::input("The app looks at most a year ahead, until {$until}.");
    }

    /**
     * @param  array{on: string, balance: array{amount: int, currency: string}, next_income: array<string, mixed>|null}  $lowest
     * @return array<string, mixed>
     */
    public static function lowest(array $lowest): array
    {
        return [...$lowest, ...self::shortBy($lowest['balance'])];
    }

    /**
     * @param  array{amount: int, currency: string}  $balance
     * @return array<string, mixed>
     */
    public static function shortBy(array $balance): array
    {
        return $balance['amount'] < 0 ? ['is_not_enough' => true, 'short_by' => Money::fromArray($balance)->absolute()->toArray()] : [];
    }

    /**
     * Something that is to come, from `ForecastMovement` of the API.
     *
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    public static function movement(array $one): array
    {
        return [
            'title' => $one['title'], 'contact' => $one['contact']['name'] ?? null, 'direction' => $one['direction'], 'amount' => $one['amount'],
            ...(($one['worth']['currency'] ?? $one['amount']['currency']) === $one['amount']['currency'] ? [] : ['worth' => $one['worth']]),
            'group' => $one['group'], 'kind' => $one['kind'],
            ...($one['planned_on'] < $one['on'] ? ['is_late' => true, 'was_planned_for' => $one['planned_on']] : []),
            ...($one['is_estimate'] ? ['amount_is_estimate' => true] : []),
            ...($one['counts'] ? [] : ['is_in_no_total' => true]),
        ];
    }
}
