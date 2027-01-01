<?php

namespace App\Modules\Reports\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\Lang;

/** What a report leaves out because the money only changed hands (NotCounted), by what it was. In and out as in the cash flow. */
final class HandedOver
{
    /** In this order; one that is not here comes after them, by the name of its category. */
    private const array KEYS = ['loan_lent', 'loan_paid_back_to_me', 'loan_borrowed', 'loan_paid_back_by_me', 'paid_for_others', 'gameya_paid', 'gameya_received'];

    public function __construct(private readonly PostedLines $lines, private readonly NotCounted $notCounted, private readonly Sums $sums) {}

    /**
     * @param  ReportFilters  $filters  those of the report, whose type does not matter here
     * @return list<array{name: string, direction: 'in'|'out', amount: Money}> only what there is
     */
    public function of(Period $period, ReportFilters $filters): array
    {
        $ids = $this->notCounted->ids();
        // Whoever asks for one category asks for nothing else.
        if ($ids === [] || $filters->categoryIds !== null) {
            return [];
        }

        $only = new ReportFilters(accountId: $filters->accountId, contactId: $filters->contactId, tagId: $filters->tagId, categoryIds: $ids);
        $rows = ManyRows::read(fn () => $this->lines->in($period, $only)->toBase()
            ->groupBy('transaction_lines.category_id', 'transactions.type')
            ->select(['transaction_lines.category_id', 'transactions.type'])
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->get());
        $entries = [];
        $categories = Category::query()->whereKey($ids)->get()->keyBy('id');
        foreach ($rows as $row) {
            $category = $categories->findOrFail($row->category_id);
            $words = "reports::custom.handed.{$category->system_key}";
            $place = array_search($category->system_key, self::KEYS, true);
            $entries[sprintf('%02d %s %s', $place === false ? count(self::KEYS) : $place, $category->id, $row->type)] = [
                'name' => Lang::has($words) ? (string) __($words) : $category->name,
                'direction' => $row->type === Transaction::INCOME ? 'in' : 'out',
                'amount' => $this->sums->money(Sums::read($row->amount)),
            ];
        }
        ksort($entries);

        return array_values($entries);
    }
}
