<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Forecast\Http\Resources\MovementResource;
use Carbon\CarbonImmutable;

/** What the acting member can spend until the next income: `SafeToSpend` in the contract (docs/01-architecture.md §10). */
final class SafeToSpend
{
    /** How far the next income can be away. */
    private const int MONTHS = 12;

    private const int COMING_UP = 5;

    public function __construct(private readonly Ahead $ahead) {}

    /**
     * @return array<string, mixed>
     */
    public function of(): array
    {
        $outlook = $this->ahead->until($this->ahead->dayIn(self::MONTHS));
        $movements = $outlook->counted();
        $payday = Curve::payday($movements, $outlook->today, $outlook->today);
        [$today, $monthEnd] = [CarbonImmutable::parse($outlook->today, 'UTC'), CarbonImmutable::parse($outlook->today, 'UTC')->endOfMonth()->startOfDay()];
        $until = $payday?->on($outlook->today) ?? $monthEnd->toDateString();
        // On the day of the income there is new money. The last day of the month still has to be paid for.
        $days = (int) $today->diffInDays(CarbonImmutable::parse($until, 'UTC')) + ($payday === null ? 1 : 0);

        $groups = [];
        foreach ($movements as $movement) {
            if (! $movement->comesIn() && $movement->on($outlook->today) <= $until) {
                $group = $groups[$movement->group] ?? ['amount' => 0, 'count' => 0];
                $groups[$movement->group] = ['amount' => Sum::of($group['amount'], -(int) $movement->worth), 'count' => $group['count'] + 1];
            }
        }
        $goesOut = Sum::of(...array_column($groups, 'amount'));
        $amount = Sum::of($outlook->inAccounts, -$goesOut);

        return [
            'amount' => $outlook->money($amount),
            'in_accounts' => $outlook->money($outlook->inAccounts),
            'goes_out' => $outlook->money($goesOut),
            'groups' => array_map(
                fn (string $group) => ['group' => $group, 'amount' => $outlook->money($groups[$group]['amount']), 'count' => $groups[$group]['count']],
                array_values(array_filter(Movement::GROUPS, fn (string $group) => isset($groups[$group]))),
            ),
            'until' => ['on' => $until, 'reason' => $payday === null ? 'month_end' : 'income', 'title' => $payday?->title],
            'days' => $days,
            'per_day' => $outlook->money(max(intdiv($amount, $days), 0)),
            'coming_up' => array_map(fn (Movement $movement) => MovementResource::of($movement, $outlook), array_slice($outlook->movements, 0, self::COMING_UP)),
            'missing_currencies' => $outlook->missingCurrencies,
        ];
    }
}
