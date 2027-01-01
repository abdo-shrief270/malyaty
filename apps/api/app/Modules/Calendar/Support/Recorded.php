<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

/** The posted transactions that the acting member sees in the calendar. */
final class Recorded
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * The biggest ones of each day, and how many there are. Of a transfer as in the forecast: the side in the accounts that count, unless both are in them.
     *
     * @param  list<string>  $accountIds  those that count
     * @return array{array<string, list<Transaction>>, array<string, int>} both by day
     */
    public function byDay(string $from, string $to, array $accountIds, int $most): array
    {
        $ranked = $this->posted()->whereBetween('occurred_on', [$from, $to])
            ->where(fn (Builder $any) => $any->whereNull('transfer_group_id')->orWhere(fn (Builder $transfer) => $transfer->whereIn('account_id', $accountIds)
                ->whereNotExists(fn (Query $other) => $other->from('transactions as other')->selectRaw('1')->whereColumn('other.workspace_id', 'transactions.workspace_id')
                    ->whereColumn('other.transfer_group_id', 'transactions.transfer_group_id')->whereColumn('other.id', '<>', 'transactions.id')->whereIn('other.account_id', $accountIds))))
            ->toBase()->select(['id', 'occurred_on'])
            ->selectRaw('row_number() over (partition by occurred_on order by base_amount desc nulls last, id) as place, count(*) over (partition by occurred_on) as of_day');
        $rows = ManyRows::read(fn () => DB::query()->fromSub($ranked, 'ranked')->where('place', '<=', $most)->orderBy('occurred_on')->orderBy('place')->get(['id', 'occurred_on', 'of_day']));

        $transactions = Transaction::query()->whereKey($rows->pluck('id')->all())->with(['contact:id,name', 'lines.category:id,name'])->get()->keyBy('id');
        $days = $counts = [];
        foreach ($rows as $row) {
            $day = (string) $row->occurred_on;
            $counts[$day] = (int) $row->of_day;
            $transaction = $transactions->get((string) $row->id);
            if ($transaction !== null) {
                $days[$day][] = $transaction;
            }
        }

        return [$days, $counts];
    }

    /**
     * What was recorded for an occurrence or paid a due.
     *
     * @return Collection<int, Transaction>
     */
    public function planned(string $from, string $to): Collection
    {
        return $this->posted()->whereBetween('occurred_on', [$from, $to])
            ->where(fn (Builder $any) => $any->whereNotNull('scheduled_occurrence_id')->orWhereIn('id', DuePayment::query()->select('transaction_id')))
            ->with(['contact:id,name', 'lines.category:id,name'])->orderBy('occurred_on')->orderBy('id')->get();
    }

    /**
     * Those that pay a due.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return array<string, string> by id
     */
    public function paying(Collection $transactions): array
    {
        return DuePayment::query()->whereIn('transaction_id', $transactions->modelKeys())->pluck('transaction_id', 'transaction_id')->all();
    }

    /**
     * The items behind transactions, of those the member sees.
     *
     * @param  iterable<Transaction>  $transactions
     * @return array<string, string> by the id of the transaction
     */
    public function items(iterable $transactions): array
    {
        $ids = [];
        foreach ($transactions as $transaction) {
            $ids[] = $transaction->scheduled_occurrence_id === null ? null : $transaction->id;
        }

        return ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->whereIn('transaction_id', array_filter($ids))->pluck('scheduled_item_id', 'transaction_id')->all();
    }

    /** @return Builder<Transaction> */
    private function posted(): Builder
    {
        $transactions = Transaction::query()->visibleTo((string) $this->context->userId())->posted();

        return $this->context->can('transactions.view') ? $transactions : $transactions->whereRaw('false');
    }
}
