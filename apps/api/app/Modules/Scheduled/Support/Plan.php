<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Scheduled\Models\ScheduledItem;
use LogicException;

/**
 * Every payment of what is paid in parts, from its terms alone. The preview shows them and saving writes them, so both say the same.
 *
 * @phpstan-type Payment array{number: int, due_on: string, direction: string, amount: int, principal: int|null, interest: int|null}
 */
final class Plan
{
    public const int MAX_PAYMENTS = 600;

    /**
     * The ones that are still to come when it is made, by day. Those of `paid_before` have the first numbers and are not in it.
     *
     * @return list<Payment>
     */
    public static function payments(ScheduledItem $item): array
    {
        $schedule = $item->schedule();
        $parts = self::parts($item);
        $payments = [];
        foreach ($schedule->between(Schedule::BEFORE_ALL, Schedule::LAST_DAY) as $index => $day) {
            $number = $item->paid_before + $index + 1;
            [$principal, $interest] = $parts[$number - 1];
            $payments[] = ['number' => $number, 'due_on' => $day, 'direction' => $item->direction, 'amount' => $principal + (int) $interest, 'principal' => $principal, 'interest' => $interest];
            if ($number === $item->turn) {
                $payments[] = ['number' => $number, 'due_on' => $day, 'direction' => ScheduledItem::INFLOW, 'amount' => $item->total?->amount ?? 0, 'principal' => null, 'interest' => null];
            }
        }

        return $payments;
    }

    /** How many there are in all, those of `paid_before` included. */
    public static function count(ScheduledItem $item): int
    {
        return $item->paid_before + ($item->schedule()->count() ?? throw new LogicException('What is paid in parts has an end.'));
    }

    /** The day of the turn, or null when it had come before the app was used. */
    public static function turnOn(ScheduledItem $item): ?string
    {
        return $item->turn === null || $item->turn <= $item->paid_before ? null : $item->schedule()->day($item->turn - $item->paid_before - 1);
    }

    /**
     * @return non-empty-list<array{int, int|null}> principal and interest by number. Interest is null where there is nothing of the kind
     */
    private static function parts(ScheduledItem $item): array
    {
        $total = $item->total ?? throw new LogicException("[{$item->kind}] is not paid in parts.");
        if ($item->kind === ScheduledItem::LOAN) {
            return self::ofLoan($item) ?? throw new LogicException('The terms were not looked at before they were stored.');
        }
        $parts = array_map(fn (int $part): array => [$part, null], LoanParts::evenly($total->amount, self::count($item)));
        if ($item->fee !== null) {
            $parts[0][1] = $item->fee->amount;
        }

        return $parts;
    }

    /**
     * @return non-empty-list<array{int, int}>|null null when there is no sensible answer, see LoanParts
     */
    public static function ofLoan(ScheduledItem $item): ?array
    {
        return LoanParts::of($item->total->amount ?? 0, $item->annual_rate ?? '0', (string) $item->rate_method, $item->schedule()->partOfYear(), self::count($item), ScheduledItem::MAX_AMOUNT);
    }
}
