<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;

/**
 * The lines of a transaction that is recorded for an item: in which categories its money is. A principal only changes hands, and
 * what goes into a gam'eya and comes out of it is saving, so both are in system categories that do not count.
 *
 * Ask before anything is locked: a category that is missing is made.
 *
 * @phpstan-type Line array{category_id?: string|null, amount?: Money}
 */
final class EntryLines
{
    // Made by PeopleLedger, for money that is paid back. They are there also while that module is off.
    private const string PAID_BACK_BY_ME = 'loan_paid_back_by_me';

    private const string PAID_BACK_TO_ME = 'loan_paid_back_to_me';

    // Ours, see ScheduledServiceProvider.
    public const string INTEREST_EARNED = 'loan_interest_earned';

    public const string GAMEYA_PAID = 'gameya_paid';

    public const string GAMEYA_RECEIVED = 'gameya_received';

    public function __construct(private readonly EnsureSystemCategory $category) {}

    /**
     * @param  Money|null  $paid  what really moved, when that is not what was planned. More or less of it is interest, never principal
     * @return list<Line> empty when nothing is known about it
     */
    public function of(ScheduledOccurrence $occurrence, ScheduledItem $item, ?Money $paid = null): array
    {
        if ($occurrence->principal === null || $occurrence->interest === null) {
            $categoryId = $this->principal($item, $occurrence->direction);

            return $categoryId === null ? [] : [['category_id' => $categoryId]];
        }
        $paid ??= $occurrence->amount;
        if ($paid->currency !== $occurrence->currency) {
            throw Refused::field('amount', 'amount_of_other_currency', ['currency' => $occurrence->currency]);
        }
        if ($paid->compare($occurrence->principal) < 0) {
            throw Refused::field('amount', 'less_than_principal');
        }

        return $this->split($item, $occurrence->principal, $paid->minus($occurrence->principal));
    }

    /**
     * All that is left of it, paid at once. What is paid for a loan is principal up to what is left of that.
     *
     * @return list<Line>
     */
    public function ofAll(ScheduledItem $item, Money $left, Money $paid): array
    {
        if ($item->kind === ScheduledItem::LOAN) {
            $principal = $paid->compare($left) < 0 ? $paid : $left;

            return $this->split($item, $principal, $paid->minus($principal));
        }
        $categoryId = $this->principal($item, $item->direction);

        return $categoryId === null ? [] : [['category_id' => $categoryId]];
    }

    /**
     * @return list<Line> none of them is zero
     */
    private function split(ScheduledItem $item, Money $principal, Money $interest): array
    {
        $ofInterest = match (true) {
            $item->kind !== ScheduledItem::LOAN => SystemCategories::BANK_FEES,
            $item->direction === ScheduledItem::INFLOW => self::INTEREST_EARNED,
            default => SystemCategories::LOAN_INTEREST,
        };

        return [
            ...$principal->isPositive() ? [['category_id' => $this->principal($item, $item->direction), 'amount' => $principal]] : [],
            ...$interest->isPositive() ? [['category_id' => $this->category->handle($ofInterest)->id, 'amount' => $interest]] : [],
        ];
    }

    private function principal(ScheduledItem $item, string $direction): ?string
    {
        $isIn = $direction === ScheduledItem::INFLOW;

        return match ($item->kind) {
            ScheduledItem::LOAN => $this->category->handle($isIn ? self::PAID_BACK_TO_ME : self::PAID_BACK_BY_ME)->id,
            ScheduledItem::GAMEYA => $this->category->handle($isIn ? self::GAMEYA_RECEIVED : self::GAMEYA_PAID)->id,
            default => $item->category_id,
        };
    }
}
