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

    private const int WAITING_INCOME = 5;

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
        // Due and not confirmed, so the money may not be there yet. It is named, or a payday would show nothing of the salary.
        $waiting = array_filter($movements, fn (Movement $movement) => $movement->isPayday && $movement->comesIn() && $movement->plannedOn <= $outlook->today);
        $goesOut = Sum::of(...array_column($groups, 'amount'));
        $amount = Sum::of($outlook->inAccounts, -$goesOut);

        $list = fn (array $some): array => array_map(fn (Movement $movement) => MovementResource::of($movement, $outlook), $some);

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
            'waiting_income' => $list(array_slice($waiting, 0, self::WAITING_INCOME)),
            'coming_up' => $list(array_slice($outlook->coming(), 0, self::COMING_UP)),
            'missing_currencies' => $outlook->missingCurrencies,
        ];
    }
}
