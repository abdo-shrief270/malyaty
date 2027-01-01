<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * What is still owed on loans and instalments, for net worth, cards and the debt plan. Owed is what is still open: the principal of a loan
 * without interest that has not come yet, and the payments of instalments without a fee. An `inflow` loan is owed to them.
 */
final class OpenDebt
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * Those the member sees, paused ones too, the one that ends first on top. Amounts are in minor units of the item, whose `direction`, `annual_rate` (null
     * without interest) and `rate_method` are on it. `due` is what is to pay by today, late payments and their interest included.
     *
     * @return list<array{item: ScheduledItem, left: int, due: int, next_on: string, next_amount: int, last_on: string, payments: int}>
     */
    public function of(string $userId): array
    {
        $items = ScheduledItem::query()->visibleTo($userId)->whereIn('kind', ScheduledItem::DEBTS)->where('status', '<>', ScheduledItem::COMPLETED)->with('contact')->get()->keyBy('id');
        $sums = $this->open($items->modelKeys())->groupBy('scheduled_item_id')->toBase()
            ->selectRaw('scheduled_item_id, sum(principal_amount)::bigint as owed, min(due_on) as next_on, max(due_on) as last_on, count(*) as payments, (array_agg(amount order by due_on))[1] as next_amount')
            ->selectRaw('coalesce(sum(amount) filter (where due_on <= ?), 0)::bigint as due', [$this->rates->today()])
            ->orderByRaw('max(due_on)')->orderBy('scheduled_item_id')->get();

        return array_values($sums->map(fn (object $row): array => [
            'item' => $items[$row->scheduled_item_id], 'left' => (int) $row->owed, 'due' => (int) $row->due, 'next_on' => $row->next_on, 'next_amount' => (int) $row->next_amount,
            'last_on' => $row->last_on, 'payments' => (int) $row->payments,
        ])->all());
    }

    /**
     * Every open payment of what the member owes, the first day first. A payment that waits to be confirmed is open.
     *
     * @return list<array{item: ScheduledItem, payments: non-empty-list<array{on: string, principal: int, interest: int}>}>
     */
    public function payments(string $userId): array
    {
        $items = ScheduledItem::query()->visibleTo($userId)->whereIn('kind', ScheduledItem::DEBTS)->where('direction', ScheduledItem::OUTFLOW)->where('status', '<>', ScheduledItem::COMPLETED)->get()->keyBy('id');
        $payments = [];
        foreach ($this->open($items->modelKeys())->orderBy('due_on')->toBase()->get(['scheduled_item_id', 'due_on', 'principal_amount', 'interest_amount']) as $one) {
            $payments[$one->scheduled_item_id][] = ['on' => $one->due_on, 'principal' => (int) $one->principal_amount, 'interest' => (int) $one->interest_amount];
        }

        return array_map(fn (string $id, array $of): array => ['item' => $items[$id], 'payments' => $of], array_keys($payments), $payments);
    }

    /**
     * What they still owed at the end of some days on what the member sees now, by the day of each transaction. A debt is there from the day it was written down, or
     * from its first payment when that is of an earlier one. What was skipped was never owed.
     *
     * @param  list<string>  $days  Y-m-d, the earliest first
     * @return list<array{item: ScheduledItem, left: array<string, int>, next_on: string|null, payments: int}> `left` has the days on which something was owed; the last two are as of now
     */
    public function owedOn(string $userId, array $days): array
    {
        $items = ScheduledItem::query()->visibleTo($userId)->whereIn('kind', ScheduledItem::DEBTS)->where('direction', ScheduledItem::OUTFLOW)->orderBy('id')->get();
        $parts = ScheduledOccurrence::query()->whereIn('scheduled_occurrences.scheduled_item_id', $items->modelKeys())
            ->leftJoin('scheduled_occurrences as settled', 'settled.id', '=', 'scheduled_occurrences.settled_with_id')
            ->leftJoin('transactions as payment', fn (JoinClause $join) => $join->whereRaw('payment.id = coalesce(settled.transaction_id, scheduled_occurrences.transaction_id)')->where('payment.status', Transaction::POSTED))
            ->where(fn (Builder $any) => $any->where('scheduled_occurrences.status', ScheduledOccurrence::OPEN)->orWhereNotNull('payment.id'))
            ->groupBy('scheduled_occurrences.scheduled_item_id', 'payment.occurred_on')->orderBy('payment.occurred_on')->toBase()
            ->selectRaw('scheduled_occurrences.scheduled_item_id, payment.occurred_on as paid_on, sum(scheduled_occurrences.principal_amount)::bigint as amount, min(scheduled_occurrences.due_on) as first_on, count(*) as payments')
            ->get()->groupBy('scheduled_item_id');
        $zone = $this->context->requireWorkspace()->workspaceTimezone();

        $debts = [];
        foreach ($items as $item) {
            /** @var Collection<int, object{paid_on: string|null, amount: int, first_on: string, payments: int}> $of by the day they were paid, null for what is open */
            $of = $parts->get($item->id) ?? collect();
            $open = $of->firstWhere('paid_on', null);
            $since = min($item->created_at->setTimezone($zone)->toDateString(), $of->whereNotNull('paid_on')->min('paid_on') ?? '9999-12-31');
            $left = [];
            foreach ($days as $day) {
                $owed = $day < $since ? 0 : (int) $of->sum(fn (object $part): int => $part->paid_on === null || $part->paid_on > $day ? (int) $part->amount : 0);
                if ($owed > 0) {
                    $left[$day] = $owed;
                }
            }
            if ($left !== []) {
                $debts[] = ['item' => $item, 'left' => $left, 'next_on' => $open?->first_on, 'payments' => (int) ($open->payments ?? 0)];
            }
        }

        return $debts;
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
