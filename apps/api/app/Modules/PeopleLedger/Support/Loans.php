<?php

namespace App\Modules\PeopleLedger\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What a loan is made of. The due is the loan; the transaction that moved the money says which due in its `source_ref`, and
 * nothing else points at it. Neither is read here through `visibleTo`: whoever shows the transaction asks its policy.
 */
final class Loans
{
    // Keys of system categories.
    public const string LENT = 'loan_lent';

    public const string BORROWED = 'loan_borrowed';

    public const string PAID_BACK_TO_ME = 'loan_paid_back_to_me';

    public const string PAID_BACK_BY_ME = 'loan_paid_back_by_me';

    /** What a client calls the directions of a due. */
    public const array DIRECTIONS = ['lent' => Due::RECEIVABLE, 'borrowed' => Due::PAYABLE];

    private const string RELATION = 'loanTransaction';

    /** @return Builder<Due> */
    public static function query(): Builder
    {
        return Due::query()->where('kind', Due::LOAN);
    }

    public static function reference(string $dueId): string
    {
        return "loan:{$dueId}";
    }

    /** The due a transaction is the money of, whether it is still there or not. */
    public static function dueIdOf(Transaction $transaction): ?string
    {
        $reference = (string) $transaction->source_ref;

        return $transaction->source === Transaction::MANUAL && str_starts_with($reference, 'loan:') ? Str::after($reference, 'loan:') : null;
    }

    /**
     * The transaction of a loan, read again.
     *
     * @return Builder<Transaction>
     */
    public static function moneyOf(string $dueId): Builder
    {
        return Transaction::query()->where('source', Transaction::MANUAL)->where('source_ref', self::reference($dueId));
    }

    /**
     * The days on which the money moved, of the loans whose money a member sees.
     *
     * @param  list<string>  $dueIds
     * @return array<string, string> Y-m-d by the id of the due
     */
    public static function daysOf(string $userId, array $dueIds): array
    {
        $ids = array_combine(array_map(self::reference(...), $dueIds), $dueIds);
        $days = [];
        foreach (Transaction::query()->visibleTo($userId)->where('source', Transaction::MANUAL)->whereIn('source_ref', array_keys($ids))->toBase()->get(['source_ref', 'occurred_on']) as $row) {
            $days[$ids[$row->source_ref]] = (string) $row->occurred_on;
        }

        return $days;
    }

    /**
     * Reads the transactions of all these loans at once, for transactionOf().
     *
     * @param  iterable<Due>  $loans
     */
    public static function loadTransactions(iterable $loans): void
    {
        $byReference = [];
        foreach ($loans as $loan) {
            $byReference[self::reference($loan->id)] = $loan;
        }
        $found = $byReference === [] ? collect() : Transaction::query()->with(['account', 'lines'])
            ->where('source', Transaction::MANUAL)->whereIn('source_ref', array_keys($byReference))->get()->keyBy('source_ref');
        foreach ($byReference as $reference => $loan) {
            $loan->setRelation(self::RELATION, $found->get($reference));
        }
    }

    public static function transactionOf(Due $loan): ?Transaction
    {
        if (! $loan->relationLoaded(self::RELATION)) {
            self::loadTransactions([$loan]);
        }

        return $loan->getRelation(self::RELATION);
    }
}
