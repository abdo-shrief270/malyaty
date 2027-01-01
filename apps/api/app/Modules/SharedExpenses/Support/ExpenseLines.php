<?php

namespace App\Modules\SharedExpenses\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;

/**
 * The lines of an expense, as the Actions of Transactions take them: the own part in its category and the parts of the others
 * in one that does not count. A line has to be more than zero, so with an own part of zero there is only the other one.
 *
 * What the line said besides (its note, its project) stays with the own part, and with the only line when there is one.
 */
final class ExpenseLines
{
    private const array DETAILS = ['note', ...TransactionLine::DIMENSIONS];

    /**
     * @param  Transaction|null  $transaction  with its lines of now, or null for a new one
     * @return list<array<string, mixed>>
     */
    public static function split(?Transaction $transaction, Money $total, int $own, ?string $categoryId, string $othersId): array
    {
        [$ownLine, $othersLine] = self::of($transaction, $othersId);
        $details = ($ownLine ?? $othersLine)?->only(self::DETAILS) ?? [];
        $lines = [];
        if ($own > 0) {
            $lines[] = [...self::named($ownLine), 'category_id' => $categoryId, 'amount' => Money::of($own, $total->currency), ...($ownLine === null ? $details : [])];
        }
        if ($own < $total->amount) {
            $lines[] = [
                // The line that was the own one becomes the other one when there is no own part.
                ...self::named($othersLine ?? ($own === 0 ? $ownLine : null)), 'category_id' => $othersId, 'amount' => Money::of($total->amount - $own, $total->currency),
                ...match (true) {
                    $own === 0 => $details,
                    // They go back to the own one.
                    $ownLine === null && $othersLine !== null => array_fill_keys(self::DETAILS, null),
                    default => [],
                },
            ];
        }

        return $lines;
    }

    /**
     * One line again.
     *
     * @return list<array<string, mixed>>
     */
    public static function whole(Transaction $transaction, ?string $categoryId, string $othersId): array
    {
        [$ownLine, $othersLine] = self::of($transaction, $othersId);
        if ($ownLine === null && $categoryId !== null && Category::query()->whereKey($categoryId)->value('is_archived')) {
            // No new line goes to an archived category, and the split has to go all the same.
            $categoryId = null;
        }

        return [[...self::named($ownLine ?? $othersLine), 'category_id' => $categoryId]];
    }

    /**
     * @return array{TransactionLine|null, TransactionLine|null}
     */
    private static function of(?Transaction $transaction, string $othersId): array
    {
        $lines = $transaction->lines ?? collect();

        return [$lines->first(fn (TransactionLine $line): bool => $line->category_id !== $othersId), $lines->first(fn (TransactionLine $line): bool => $line->category_id === $othersId)];
    }

    /**
     * @return array{id?: string}
     */
    private static function named(?TransactionLine $line): array
    {
        return $line === null ? [] : ['id' => $line->id];
    }
}
