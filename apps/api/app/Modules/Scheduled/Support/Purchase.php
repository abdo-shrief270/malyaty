<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Support\Arr;

/**
 * A purchase on a card that is paid in instalments instead. It goes, and each payment has one category and nothing else, so one that says more about
 * its money is refused: a report would lose that.
 *
 * @phpstan-import-type ItemData from ItemInput
 */
final class Purchase
{
    /**
     * @param  ItemData  $data  of the item
     * @return ItemData with what the purchase says where the item says nothing
     */
    public static function give(Transaction $purchase, array $data): array
    {
        self::ensureFits($purchase, $data);
        if ($purchase->lines->count() > 1 && ! isset($data['category_id'])) {
            throw Refused::field('purchase_id', 'purchase_does_not_fit');
        }

        return ['total' => $purchase->amount, ...$data] + ['category_id' => $purchase->lines->first()?->category_id, 'contact_id' => $purchase->contact_id];
    }

    /**
     * @param  ItemData  $data  without an account it is only looked at
     */
    public static function ensureFits(Transaction $purchase, array $data): void
    {
        if (($data['kind'] ?? null) !== ScheduledItem::CARD_INSTALLMENT) {
            throw Refused::field('purchase_id', 'not_for_kind');
        }
        $isOnCard = isset($data['account_id']) ? $purchase->account_id === $data['account_id'] : $purchase->account->type === Account::CREDIT_CARD;
        $saysMore = $purchase->lines->contains(fn (TransactionLine $line): bool => array_filter(Arr::only($line->getAttributes(), TransactionLine::DIMENSIONS)) !== []);
        if (! $isOnCard || $saysMore || $purchase->type !== Transaction::EXPENSE || ! $purchase->isPosted() || $purchase->scheduled_occurrence_id !== null || $purchase->branch_id !== null) {
            throw Refused::field('purchase_id', 'purchase_does_not_fit');
        }
    }
}
