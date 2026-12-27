<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Transactions\Models\Transaction;
use Closure;
use Illuminate\Support\Collection;

/**
 * Who needs a transaction to stay as it is. This module does not know what the others do with one, so a module that builds
 * on transactions (a settled due, a closed reconciliation, a claim under approval) says so from the `boot()` of its
 * service provider:
 *
 *     $this->app->make(TransactionHolds::class)->register('settlement', fn (array $ids): array => DuePayment::query()
 *         ->whereIn('transaction_id', $ids)->pluck('transaction_id')->unique()
 *         ->mapWithKeys(fn (string $id) => [$id => new TransactionHold(__('settlement::errors.pays_a_due'), allows: [TransactionHold::DETAILS])])
 *         ->all());
 *
 * It gets many ids at once, because a list asks for its whole page, and leaves out the ones it does not hold. Under a
 * change it is asked again while the row is locked `for update`: write your own row through Support\EntryTransactions, and
 * either the check sees it or your row waits for the change. What is held answers `409 transaction_in_use`; the message
 * reaches whoever may see the transaction, so it names nothing private.
 *
 * Both sides of a transfer are asked for, and one that is held holds both. Who does not see the held side reads nothing of
 * it, and cannot change the other one anyway: they get the 403 for a side that is hidden. Your own Actions pass `by: '<module>'` to the
 * Actions here, and your hold does not stand in their way.
 */
final class TransactionHolds
{
    /** @var array<string, Closure(list<string>): array<string, TransactionHold>> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(list<string>): array<string, TransactionHold>  $holds  gets transaction ids, answers by id
     */
    public function register(string $module, Closure $holds): void
    {
        $this->checks[$module] = $holds;
    }

    /**
     * What holds each of these, for `can` and `in_use_by`. A list calls it once for its page.
     *
     * @param  iterable<Transaction>  $transactions  with their `legs`
     * @param  string  $userId  who is going to read them
     */
    public function load(iterable $transactions, string $userId): void
    {
        $sides = [];
        foreach ($transactions as $transaction) {
            $sides[$transaction->id] = self::sidesFor($transaction, $userId);
        }
        $holds = $this->of(array_values(array_unique(array_merge(...array_values($sides)))), null);

        foreach ($transactions as $transaction) {
            $transaction->rememberHolds(array_merge(...array_map(fn (string $id) => $holds[$id] ?? [], $sides[$transaction->id])));
        }
    }

    /**
     * Refuses what a module does not allow.
     *
     * @param  Collection<int, Transaction>  $sides  both of a transfer, or the one
     * @param  string  $what  a constant of TransactionHold
     * @param  string|null  $by  the module that is doing this, whose own hold does not count
     */
    public function ensureAllowed(Collection $sides, string $what, ?string $by): void
    {
        foreach ($this->of(array_values($sides->pluck('id')->all()), $by) as $holds) {
            foreach ($holds as $module => $hold) {
                if (! $hold->allows($what)) {
                    throw Refused::inUse($module, $hold->message);
                }
            }
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, TransactionHold>> by transaction, then by module
     */
    private function of(array $ids, ?string $by): array
    {
        $found = [];
        foreach ($ids === [] ? [] : $this->checks as $module => $holds) {
            foreach ($module === $by ? [] : $holds($ids) as $id => $hold) {
                $found[$id][$module] = $hold;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function sidesFor(Transaction $transaction, string $userId): array
    {
        $other = $transaction->counterpartFor($userId);

        return $other === null ? [$transaction->id] : [$transaction->id, $other->id];
    }
}
