<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DueStarts;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\ManyRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What was still to pay of the payable dues at the end of some days. A due counts from the day it was written down, or from an earlier one:
 * that of its first payment, or that on which its money was borrowed (DueStarts). A cancelled one never counts. Shared by all who hold `dues.view`, as the dues are.
 *
 * @phpstan-type Owed array{due: Due, left: array<string, int>}
 */
final class OwedDues
{
    public function __construct(private readonly WorkspaceContext $context, private readonly DueStarts $starts) {}

    /**
     * @param  non-empty-list<string>  $days  the earliest first
     * @return list<Owed> what was left on each day it was owed, in minor units of the due
     */
    public function on(array $days): array
    {
        $payments = DuePayment::query()->toBase()
            ->join('transactions', 'transactions.id', '=', 'due_payments.transaction_id')
            ->where('transactions.status', Transaction::POSTED)
            ->whereNull('transactions.deleted_at');
        $paid = ManyRows::read(fn () => $payments->whereIn('due_payments.due_id', $this->dues($days[0])->select('dues.id'))
            ->groupBy('due_payments.due_id', 'transactions.occurred_on')
            ->selectRaw('due_payments.due_id, transactions.occurred_on, sum(due_payments.amount)::bigint as amount')
            ->orderBy('transactions.occurred_on')
            ->get())->groupBy('due_id');
        $zone = $this->context->requireWorkspace()->workspaceTimezone();

        $dues = ManyRows::read(fn () => $this->dues($days[0])->with('contact')->orderBy('dues.id')->get());
        $starts = $this->starts->of((string) $this->context->userId(), $dues);

        $owed = [];
        foreach ($dues as $due) {
            $of = ($paid[$due->id] ?? collect())->all();
            $since = min(Carbon::parse($due->created_at)->setTimezone($zone)->toDateString(), $of[0]->occurred_on ?? '9999-12-31', $starts[$due->id] ?? '9999-12-31');
            $left = [];
            $amount = $due->amount->amount;
            foreach ($days as $day) {
                while ($of !== [] && $of[0]->occurred_on <= $day) {
                    $amount -= array_shift($of)->amount;
                }
                if ($since <= $day && $amount > 0) {
                    $left[$day] = $amount;
                }
            }
            if ($left !== []) {
                $owed[] = ['due' => $due, 'left' => $left];
            }
        }

        return $owed;
    }

    /**
     * The ones that were owed on that day or after it.
     *
     * @return Builder<Due>
     */
    private function dues(string $from): Builder
    {
        return Due::query()->where('dues.direction', Due::PAYABLE)->where('dues.status', '<>', Due::CANCELLED)
            ->where(fn (Builder $either) => $either->whereIn('dues.status', Due::OUTSTANDING)
                ->orWhereHas('payments.transaction', fn (Builder $transaction) => $transaction->where('occurred_on', '>', $from)));
    }
}
