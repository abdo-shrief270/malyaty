<?php

namespace App\Modules\Planning\Debts;

use App\Modules\CreditCards\Support\Percent;
use App\Modules\CreditCards\Support\StatementState;

/**
 * Pays debts month by month, until nothing is left. It touches no database. What happens in a month is in the description of `GET /debt-plan`.
 */
final class Payoff
{
    /** 50 years. */
    public const int MONTHS = 600;

    /** A debt that grows for 50 years would pass an integer. It never ends, so nobody sees the amount. */
    private const int LIMIT = 100_000_000_000_000_000;

    /**
     * @param  list<Debt>  $debts  in one currency, in the order in which they get what is extra
     * @param  string  $today  Y-m-d
     * @param  int|null  $extra  each month. Null when each debt is paid by itself, and what one frees is not used for the others
     * @return list<array{ends: int|null, interest: int}> of each debt: the month in which it is paid, 0 for this one, and what it cost
     */
    public static function of(array $debts, string $today, ?int $extra): array
    {
        $month = self::month($today);
        $left = array_map(fn (Debt $debt): int => $debt->left, $debts);
        $interest = array_map(fn (Debt $debt): int => $debt->fee, $debts);
        $ends = array_fill(0, count($debts), null);
        $next = array_fill(0, count($debts), 0);
        $free = $extra ?? 0;
        // By month, what the debts that ended do not ask for any more.
        $freed = [];

        for ($at = 0; $at < self::MONTHS && in_array(null, $ends, true); $at++, $month++) {
            foreach ($debts as $key => $debt) {
                if ($ends[$key] !== null) {
                    continue;
                }
                if ($debt->card !== null) {
                    $left[$key] -= self::leastOf($debt->card, $left[$key], $at, $month);
                }
                while ($left[$key] > 0 && isset($debt->payments[$next[$key]]) && self::month($debt->payments[$next[$key]]['on']) <= $month) {
                    [$paidOff, $cost] = self::payment($debt, $next[$key]++, $left[$key]);
                    $left[$key] -= $paidOff;
                    $interest[$key] += $cost;
                }
            }

            $free += $freed[$month] ?? 0;
            $pool = $free;
            foreach ($debts as $key => $debt) {
                if ($ends[$key] === null) {
                    $paid = min($pool, $left[$key]);
                    $left[$key] -= $paid;
                    $pool -= $paid;
                }
                if ($ends[$key] === null && $left[$key] === 0) {
                    $ends[$key] = $at;
                    // From the next month on, and not before it would have asked for something.
                    $from = max($month + 1, self::month($debt->startsOn() ?? $today));
                    $freed[$from] = ($freed[$from] ?? 0) + ($extra === null ? 0 : $debt->monthly);
                }
                if ($debt->card !== null && $left[$key] > 0) {
                    $cost = self::interestOf($debt->card, $left[$key], $at, $month);
                    $left[$key] = min($left[$key] + $cost, self::LIMIT);
                    $interest[$key] = min($interest[$key] + $cost, self::LIMIT);
                }
            }
        }

        return array_map(fn (?int $end, int $cost): array => ['ends' => $end, 'interest' => $cost], $ends, $interest);
    }

    /** What a card asks for, when its day to pay comes in this month or came before. */
    private static function leastOf(CardTerms $card, int $left, int $at, int $month): int
    {
        $from = self::month($card->from);
        if ($month < $from) {
            return 0;
        }
        // The first time it is the statement that is there, and a part of it may be paid.
        $least = $at === 0 || $month === $from ? max(0, $card->minimum - $card->paid) : max(StatementState::least($left, $card->percent), $card->least);

        return min($left, $least);
    }

    private static function interestOf(CardTerms $card, int $left, int $at, int $month): int
    {
        $from = self::month($card->from);

        return $month < $from || ($at === 0 && $card->isCharged) ? 0 : Percent::of(max($left - ($at === 0 || $month === $from ? $card->since : 0), 0), $card->interest);
    }

    /**
     * @return array{int, int} what a payment pays off, and its interest
     */
    private static function payment(Debt $debt, int $number, int $left): array
    {
        ['left' => $planned, 'interest' => $interest] = $debt->payments[$number];
        $amount = $planned - ($debt->payments[$number + 1]['left'] ?? 0) + $interest;
        if ($debt->onWhatIsLeft && $left < $planned) {
            // In the same proportion, because it is a percentage of what is left. Half up, as LoanParts rounds.
            $interest = (int) bcadd(bcdiv(bcmul((string) $interest, (string) $left), (string) $planned, 4), '0.5', 0);
        }

        return [min($left, $amount - $interest), $interest];
    }

    /** Counted from the year 0, so that the next one is one more. */
    private static function month(string $day): int
    {
        return (int) substr($day, 0, 4) * 12 + (int) substr($day, 5, 2) - 1;
    }
}
