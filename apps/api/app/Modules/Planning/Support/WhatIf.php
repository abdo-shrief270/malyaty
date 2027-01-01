<?php

namespace App\Modules\Planning\Support;

use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Curve;
use App\Modules\Forecast\Support\EverydaySpending;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Outlook;
use App\Modules\Kernel\Money\Money;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Scheduled\Support\Schedule;
use Carbon\CarbonImmutable;

/**
 * The forecast of the acting member with changes on top of it. It is asked once what is coming, and then for as many lists of changes as there are.
 *
 * @phpstan-import-type Adjustment from Scenario
 * @phpstan-import-type Purchase from Scenario
 * @phpstan-import-type Monthly from Scenario
 */
final class WhatIf
{
    public const string ITEM_MISSING = 'item_missing';

    public const string DAY_PASSED = 'day_passed';

    public const string RATE_MISSING = 'rate_missing';

    /** All days of the item are in an account whose money does not count, such as a credit card. */
    public const string NOT_COUNTED = 'not_counted';

    /**
     * @param  array{per_day: int, from: string, to: string}|null  $everyday
     */
    private function __construct(private readonly Ahead $ahead, private readonly SeenItems $items, public readonly Outlook $outlook, public readonly ?array $everyday, public readonly Curve $plain) {}

    public static function of(int $months, bool $withEveryday): self
    {
        $ahead = app(Ahead::class);
        $outlook = $ahead->until($ahead->dayIn($months));
        $everyday = $withEveryday ? app(EverydaySpending::class)->of($outlook) : null;

        return new self($ahead, app(SeenItems::class), $outlook, $everyday, Curve::of($outlook, $outlook->counted(), $everyday['per_day'] ?? 0));
    }

    /**
     * @param  list<Adjustment>  $adjustments
     * @param  array<string, string>|null  $seen  what SeenItems says about their items, when that is known already
     * @return array{curve: Curve, ignored: list<array{index: int, reason: string}>}
     */
    public function with(array $adjustments, ?array $seen = null): array
    {
        $seen ??= $this->items->titles(array_column($adjustments, 'item_id'));
        [$worth] = $this->ahead->worth(array_map(Money::fromArray(...), array_filter(array_map(fn (array $one) => $one['amount'] ?? null, $adjustments))));
        $movements = $this->outlook->counted();
        $ignored = [];
        foreach ($adjustments as $index => $one) {
            $reason = match (true) {
                isset($one['item_id']) && ! isset($seen[$one['item_id']]) => self::ITEM_MISSING,
                $one['type'] === Scenario::PURCHASE && $one['on'] < $this->outlook->today => self::DAY_PASSED,
                isset($one['amount']) && ! isset($worth[$index]) => self::RATE_MISSING,
                default => isset($one['item_id']) ? $this->uncounted($one['item_id']) : null,
            };
            if ($reason !== null) {
                $ignored[] = ['index' => $index, 'reason' => $reason];

                continue;
            }
            $movements = match ($one['type']) {
                Scenario::LEAVE_OUT => array_filter($movements, fn (Movement $movement) => $movement->itemId !== $one['item_id']),
                Scenario::CHANGE_ITEM => array_map(fn (Movement $movement) => $movement->itemId === $one['item_id'] && substr($movement->plannedOn, 0, 7) >= $one['from']
                    ? $movement->withAmount(Money::fromArray($one['amount']), $worth[$index])
                    : $movement, $movements),
                Scenario::PURCHASE => $one['on'] > $this->outlook->until ? $movements : [...$movements, $this->movement($one, $one['on'], $worth[$index])],
                default => [...$movements, ...array_map(fn (string $on) => $this->movement($one, $on, $worth[$index]), $this->days($one['on']))],
            };
        }
        // The next income has to be the first one in the order of the days.
        $movements = array_values($movements);
        usort($movements, fn (Movement $a, Movement $b) => $a->on($this->outlook->today) <=> $b->on($this->outlook->today));

        return ['curve' => Curve::of($this->outlook, $movements, $this->everyday['per_day'] ?? 0), 'ignored' => $ignored];
    }

    /** Why the forecast has the days of an item and counts none of them. Null when one counts, or when there are none. */
    private function uncounted(string $itemId): ?string
    {
        $days = array_filter($this->outlook->movements, fn (Movement $movement) => $movement->itemId === $itemId);
        if ($days === [] || array_any($days, fn (Movement $movement) => $movement->counts)) {
            return null;
        }

        return array_any($days, fn (Movement $movement) => $movement->worth === null) ? self::RATE_MISSING : self::NOT_COUNTED;
    }

    /** @return list<string> */
    private function days(string $first): array
    {
        $yesterday = CarbonImmutable::parse($this->outlook->today, 'UTC')->subDay()->toDateString();

        return new Schedule('monthly', 1, $first)->between($yesterday, $this->outlook->until);
    }

    /**
     * @param  Purchase|Monthly  $one
     */
    private function movement(array $one, string $on, int $worth): Movement
    {
        $sign = ($one['direction'] ?? 'out') === 'in' ? 1 : -1;

        return new Movement(
            plannedOn: $on, amount: Money::fromArray($one['amount'])->times($sign), group: $sign > 0 ? Movement::INCOME : Movement::BILLS, kind: $one['type'],
            record: ['forecast_scenario', ''], title: $one['title'], isPayday: $sign > 0, worth: $worth * $sign, counts: true,
        );
    }
}
