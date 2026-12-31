<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/** The `meta.totals` of a list of dues: all rows its filters match, on any page. */
final class DueTotals
{
    public function __construct(private readonly BaseTotals $base) {}

    /**
     * @param  Builder<Due>  $dues  filtered, without an order
     * @return array<string, mixed> `DueTotals` in the contract
     */
    public function of(Builder $dues): array
    {
        $rows = (clone $dues)->toBase()->where('status', '<>', Due::CANCELLED)
            ->groupBy('direction', 'currency')
            ->selectRaw('direction, currency, sum(amount) as amount, sum('.Due::REMAINING_SQL.') as remaining')
            ->get();

        $groups = array_fill_keys(['receivable.amount', 'receivable.remaining', 'payable.amount', 'payable.remaining'], []);
        foreach ($rows as $row) {
            // More than an integer holds becomes the largest one, which BaseTotals cannot add to anything either.
            $groups[$row->direction.'.amount'][] = Money::of((int) $row->amount, $row->currency);
            $groups[$row->direction.'.remaining'][] = Money::of((int) $row->remaining, $row->currency);
        }
        $result = $this->base->of($groups);
        $totals = $result['totals'];

        return [
            Due::RECEIVABLE => ['amount' => $totals['receivable.amount'], 'remaining' => $totals['receivable.remaining']],
            Due::PAYABLE => ['amount' => $totals['payable.amount'], 'remaining' => $totals['payable.remaining']],
            'is_converted' => $result['is_converted'],
            'unconverted_currencies' => $result['unconverted_currencies'],
        ];
    }
}
