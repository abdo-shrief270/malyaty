<?php

namespace App\Modules\Reports\Support;

use App\Modules\Categories\Models\Taggable;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What every report on income and expenses adds up: the lines of the posted transactions the acting member may see, in a
 * period, with these filters. Transfers are not in it.
 *
 *     $lines->in($period, $filters)->toBase()
 *         ->groupBy('transaction_lines.project_id')
 *         ->select('transaction_lines.project_id')
 *         ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
 *         ->get();
 *
 * The tables are called `transactions` and `transaction_lines`: name the columns with them. Add up `base_amount` of the
 * lines, in the database, and read the sum as text (Sums).
 */
final class PostedLines
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @return Builder<Transaction>
     */
    public function in(Period $period, ReportFilters $filters = new ReportFilters): Builder
    {
        $transactions = Transaction::query()->visibleTo((string) $this->context->userId())->posted()
            ->whereBetween('transactions.occurred_on', [$period->from, $period->to])
            // A line has no visibility of its own, so it is only ever read through its transaction. The workspace is compared in
            // a way no index can answer: with `=`, PostgreSQL goes through all lines of the workspace for each transaction
            // while its statistics are old, right after an import. That took 30 seconds for 50,000 transactions.
            ->join('transaction_lines', fn (JoinClause $join) => $join->on('transaction_lines.transaction_id', '=', 'transactions.id')
                ->whereRaw('transaction_lines.workspace_id is not distinct from transactions.workspace_id'));

        $filters->type === null
            ? $transactions->where('transactions.type', '<>', Transaction::TRANSFER)
            : $transactions->where('transactions.type', $filters->type);
        if ($filters->accountId !== null) {
            $transactions->where('transactions.account_id', $filters->accountId);
        }
        if ($filters->contactId !== null) {
            $transactions->where('transactions.contact_id', $filters->contactId);
        }
        if ($filters->tagId !== null) {
            // Not taggedWith(), which joins the tags and reads all links of the tag for each transaction, for the same reason.
            $transactions->whereExists(Taggable::query()
                ->where('tag_id', $filters->tagId)
                ->where('taggable_type', (new Transaction)->getMorphClass())
                ->whereColumn('taggables.taggable_id', 'transactions.id')
                ->toBase());
        }
        if ($filters->categoryIds !== null) {
            $transactions->whereIn('transaction_lines.category_id', $filters->categoryIds);
        }

        return $transactions;
    }
}
