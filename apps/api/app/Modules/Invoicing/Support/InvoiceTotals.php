<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\BaseTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Period;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/** The `meta.totals` of a list of invoices: all its filters match, on any page. They are counted from the dues. */
final class InvoiceTotals
{
    public function __construct(private readonly BaseTotals $base, private readonly ExchangeRates $rates) {}

    /**
     * @param  Builder<Invoice>  $invoices  filtered, without an order
     * @return array<string, mixed> `InvoiceTotals` in the contract
     */
    public function of(Builder $invoices): array
    {
        $dueIds = (clone $invoices)->whereNotNull('due_id')->select('due_id')->toBase();
        $today = $this->rates->today();
        $dues = Due::query()->toBase()->whereIn('id', $dueIds)->where('status', '<>', Due::CANCELLED)->groupBy('currency')->select('currency')
            ->selectRaw('sum(amount)::text as billed, sum(settled_amount)::text as paid, sum(amount - settled_amount)::text as open, sum(case when due_on < ? then amount - settled_amount else 0 end)::text as overdue', [$today])
            ->get();
        $month = Period::monthTo($today);
        // Of a payment everybody is told the amount and the day, whoever made it.
        $paid = DuePayment::query()->toBase()->whereIn('due_payments.due_id', $dueIds)
            ->join('transactions', 'transactions.id', '=', 'due_payments.transaction_id')
            ->where('transactions.status', Transaction::POSTED)->whereBetween('transactions.occurred_on', [$month->from, $month->to])
            ->groupBy('due_payments.currency')->selectRaw('due_payments.currency, sum(due_payments.amount)::text as amount')->get();

        $of = fn (Collection $rows, string $column): array => array_values($rows->map(fn (stdClass $row): Money => Money::of((int) $row->{$column}, $row->currency))->all());
        $result = $this->base->of([
            'billed' => $of($dues, 'billed'), 'paid' => $of($dues, 'paid'), 'open' => $of($dues, 'open'), 'overdue' => $of($dues, 'overdue'),
            'paid_this_month' => $of($paid, 'amount'),
        ]);

        return [...$result['totals'], 'is_converted' => $result['is_converted'], 'unconverted_currencies' => $result['unconverted_currencies']];
    }
}
