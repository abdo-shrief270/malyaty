<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use Illuminate\Database\Eloquent\Builder;

/**
 * What is still owed on loans and instalments, for net worth, cards and the debt plan. Owed is what is still open: the principal of a loan
 * without interest that has not come yet, and the payments of instalments without a fee. An `inflow` loan is owed to them.
 */
final class OpenDebt
{
    /**
     * Those the member sees, paused ones too, the one that ends first on top.
     *
     * @return list<array{item: ScheduledItem, left: int, next_on: string, next_amount: int, last_on: string, payments: int}> `left` and `next_amount`
     *                                                                                                                        in minor units of the item. Its `direction`, `annual_rate` (null without interest) and `rate_method` are on it
     */
    public function of(string $userId): array
    {
        $items = ScheduledItem::query()->visibleTo($userId)->whereIn('kind', ScheduledItem::DEBTS)->where('status', '<>', ScheduledItem::COMPLETED)->get()->keyBy('id');
        $sums = $this->open($items->modelKeys())->groupBy('scheduled_item_id')->toBase()
            ->selectRaw('scheduled_item_id, sum(principal_amount)::bigint as owed, min(due_on) as next_on, max(due_on) as last_on, count(*) as payments, (array_agg(amount order by due_on))[1] as next_amount')
            ->orderByRaw('max(due_on)')->orderBy('scheduled_item_id')->get();

        return array_values($sums->map(fn (object $row): array => [
            'item' => $items[$row->scheduled_item_id], 'left' => (int) $row->owed, 'next_on' => $row->next_on, 'next_amount' => (int) $row->next_amount,
            'last_on' => $row->last_on, 'payments' => (int) $row->payments,
        ])->all());
    }

    /**
     * What the bank keeps of the limit of each card for instalments that are still to come.
     *
     * @param  list<string>  $accountIds  that went through `visibleTo`. An item is seen by whoever sees its account
     * @return array<string, int> minor units by account, without those that have none
     */
    public function keptOnCards(array $accountIds): array
    {
        return ScheduledOccurrence::query()->join('scheduled_items as i', 'i.id', '=', 'scheduled_item_id')
            ->whereIn('i.account_id', $accountIds)->where('i.kind', ScheduledItem::CARD_INSTALLMENT)->whereNull('i.deleted_at')
            ->where('scheduled_occurrences.status', ScheduledOccurrence::OPEN)->groupBy('i.account_id')
            ->selectRaw('i.account_id, sum(scheduled_occurrences.principal_amount)::bigint as kept')->toBase()->pluck('kept', 'account_id')
            ->map(fn (mixed $kept): int => (int) $kept)->all();
    }

    /**
     * @param  array<string>  $itemIds
     * @return Builder<ScheduledOccurrence>
     */
    private function open(array $itemIds): Builder
    {
        return ScheduledOccurrence::query()->whereIn('scheduled_item_id', $itemIds)->where('status', ScheduledOccurrence::OPEN);
    }
}
