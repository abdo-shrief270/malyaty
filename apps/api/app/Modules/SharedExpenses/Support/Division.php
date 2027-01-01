<?php

namespace App\Modules\SharedExpenses\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Models\SharedExpense;

/**
 * What each share comes to. In whole minor units, and together exactly the expense.
 *
 * @phpstan-type ShareInput array{contact_id: string|null, amount?: Money, percent?: int}
 * @phpstan-type PlannedShare array{contact_id: string|null, amount: int, percent: int|null}
 */
final class Division
{
    /** 100 percent, in the hundredths a share is typed in. */
    public const int WHOLE = 10000;

    /**
     * @param  non-empty-list<ShareInput>  $shares  with `amount` for `exact`, and `percent` in hundredths for `percent`
     * @return non-empty-list<PlannedShare>
     */
    public static function plan(Money $total, string $method, array $shares): array
    {
        $amounts = match ($method) {
            SharedExpense::EXACT => self::exact($total, $shares),
            SharedExpense::PERCENT => self::byWeight($total->amount, array_map(fn (array $share): int => $share['percent'] ?? 0, $shares)),
            default => self::byWeight($total->amount, array_fill(0, count($shares), 1)),
        };

        $plan = $problems = [];
        foreach ($shares as $index => $share) {
            if ($share['contact_id'] !== null && $amounts[$index] < 1) {
                $problems[self::field($index, $method)] = 'share_is_zero';
            }
            $plan[] = ['contact_id' => $share['contact_id'], 'amount' => $amounts[$index], 'percent' => $method === SharedExpense::PERCENT ? $share['percent'] ?? 0 : null];
        }

        return $problems === [] ? $plan : throw Refused::fields($problems);
    }

    /**
     * @param  list<PlannedShare>  $plan
     */
    public static function ownOf(array $plan): int
    {
        return array_find($plan, fn (array $share): bool => $share['contact_id'] === null)['amount'] ?? 0;
    }

    /** What somebody typed for a share, for an error about its amount. */
    public static function field(int $index, string $method): string
    {
        return "shares.{$index}.".[SharedExpense::EXACT => 'amount', SharedExpense::PERCENT => 'percent', SharedExpense::EQUAL => 'contact_id'][$method];
    }

    /**
     * Rounds every part down and gives what is left, one unit each, to those that lost the most, the first ones first.
     *
     * @param  non-empty-list<int>  $weights  up to 10000 each, and in sum
     * @return non-empty-list<int>
     */
    public static function byWeight(int $total, array $weights): array
    {
        $whole = array_sum($weights);
        // In two steps, because the total times a weight can be more than an integer holds.
        [$each, $rest] = [intdiv($total, $whole), $total % $whole];
        $parts = array_map(fn (int $weight): int => $each * $weight + intdiv($rest * $weight, $whole), $weights);
        $lost = array_map(fn (int $weight): int => ($rest * $weight) % $whole, $weights);
        // A stable sort: ties stay in their order.
        arsort($lost);
        foreach (array_slice(array_keys($lost), 0, $total - array_sum($parts)) as $index) {
            $parts[$index]++;
        }

        return array_values($parts);
    }

    /**
     * @param  non-empty-list<ShareInput>  $shares
     * @return non-empty-list<int>
     */
    private static function exact(Money $total, array $shares): array
    {
        $amounts = $problems = [];
        foreach ($shares as $index => $share) {
            $amount = $share['amount'] ?? Money::zero($total->currency);
            if ($amount->currency !== $total->currency) {
                $problems["shares.{$index}.amount"] = 'share_of_other_currency';
            }
            $amounts[] = $amount->amount;
        }
        // At most 50 of them, each far below the size of an integer.
        if ($problems === [] && array_sum($amounts) !== $total->amount) {
            $problems['shares'] = 'shares_do_not_add_up';
        }

        return $problems === [] ? $amounts : throw Refused::fields($problems);
    }
}
