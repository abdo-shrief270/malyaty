<?php

namespace App\Modules\Reports\Support;

use App\Modules\Categories\Models\Taggable;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What every report on income and expenses adds up: the lines of the posted transactions the acting member may see, in a
 * period, with these filters. Transfers are not in it, and neither are the lines of money that only changed hands (NotCounted),
 * unless their category is the one asked for.
 *
 *     ManyRows::read(fn () => $lines->in($period, $filters)->toBase()
 *         ->groupBy('transaction_lines.project_id')
 *         ->select('transaction_lines.project_id')
 *         ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
 *         ->get());
 *
 * The tables are called `transactions` and `transaction_lines`: name the columns with them. Add up `base_amount` of the
 * lines, in the database, and read the sum as text (Sums). Always inside ManyRows::read(), or the wrong plan takes minutes.
 */
final class PostedLines
{
    public function __construct(private readonly WorkspaceContext $context, private readonly NotCounted $notCounted) {}

    /**
     * @return Builder<Transaction>
     */
    public function in(Period $period, ReportFilters $filters = new ReportFilters): Builder
    {
        $transactions = Transaction::query()->visibleTo((string) $this->context->userId())->posted()
            ->whereBetween('transactions.occurred_on', [$period->from, $period->to])
            // A line has no visibility of its own, so it is only ever read through its transaction.
            ->join('transaction_lines', fn (JoinClause $join) => $join->on('transaction_lines.transaction_id', '=', 'transactions.id')
                ->on('transaction_lines.workspace_id', '=', 'transactions.workspace_id'));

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
        } elseif (($ids = $this->notCounted->ids()) !== []) {
            $transactions->where(fn (Builder $lines) => $lines->whereNull('transaction_lines.category_id')->orWhereNotIn('transaction_lines.category_id', $ids));
        }

        return $transactions;
    }
}
