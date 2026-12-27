<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Categories\Actions\SyncTags;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Events\TransactionPosted;
use App\Modules\Transactions\Events\TransactionVoided;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one place where transactions are written. It takes the locks, stores the rows with their lines, moves the balances by
 * the difference, writes the activity log and raises the events. What changes is the business of the Actions, and which
 * fields fit together that of EntryAssembler.
 *
 * Lock order, for every change: the accounts of the rows (`for key share`, against hiding, archiving and deleting them),
 * the rows themselves in the order of their ids (`for update`), then what a request names newly, and last, once for
 * everything, the balances. See README.md.
 */
final class TransactionBook
{
    private int $depth = 0;

    /** @var list<array{string, Money}> what the balances have to move by before the transaction ends */
    private array $moves = [];

    /** @var list<TransactionEffectChanged> */
    private array $changes = [];

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AccountBalances $balances,
        private readonly TransactionHolds $holds,
        private readonly SyncTags $syncTags,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Runs several changes as one: all of them or none, with every balance moved once at the end. For a module that records
     * or changes more than one transaction in a database transaction of its own (a claim with many expenses): each on its
     * own would lock the balances in the order they come, and two such jobs could wait for each other for good.
     *
     *     $this->book->together(function () use ($claim) {
     *         foreach ($claim->transactions as $transaction) {
     *             $this->post->handle($transaction, by: 'claims');
     *         }
     *     });
     *
     * Do not read a balance inside it: it is not moved yet.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function together(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            $before = [$this->moves, $this->changes];
            $this->depth++;
            try {
                $result = $work();
                if ($this->depth === 1) {
                    $this->settle();
                }

                return $result;
            } catch (Throwable $e) {
                // Its savepoint takes back what it wrote, and somebody may go on after it.
                [$this->moves, $this->changes] = $before;

                throw $e;
            } finally {
                $this->depth--;
            }
        });
    }

    /**
     * Locks the transactions the acting member may see, with the other sides of transfers. What is not in the answer does
     * not exist for them.
     *
     * @param  list<string>  $ids
     * @return array<string, Transaction> by id, with `legs` and `lines`
     */
    public function lock(array $ids): array
    {
        return RowsMoved::retry(function () use ($ids): array {
            $userId = (string) $this->context->userId();
            $asked = Transaction::query()->visibleTo($userId)->whereKey($ids)->get(['id', 'account_id', 'transfer_group_id']);
            $groups = array_values(array_unique(array_filter($asked->pluck('transfer_group_id')->all())));
            // Whoever may see it: both sides change together, or neither does.
            $all = $groups === [] ? $asked : $asked->merge(Transaction::query()->whereIn('transfer_group_id', $groups)->get(['id', 'account_id', 'transfer_group_id']));

            $accountIds = array_values(array_unique($all->pluck('account_id')->all()));
            // Only held, not read. Nobody hides one of them from here on, and what was hidden a moment ago is seen below.
            Account::query()->whereKey($accountIds)->orderBy('id')->lock('for key share')->get(['id']);

            $rows = Transaction::query()->whereKey($all->modelKeys())->orderBy('id')->lockForUpdate()->get();
            if (array_diff($rows->pluck('account_id')->all(), $accountIds) !== []) {
                throw new RowsMoved;
            }
            $rows->load('lines');

            foreach ($rows->whereNotNull('transfer_group_id')->groupBy('transfer_group_id') as $sides) {
                foreach ($sides as $side) {
                    $side->setRelation('legs', $sides);
                }
            }

            return $rows->filter(fn (Transaction $row) => in_array($row->id, $ids, true) && $row->isVisibleTo($userId))->keyBy('id')->all();
        });
    }

    /**
     * Changes a transaction, or both sides of a transfer.
     *
     * @param  Closure(Transaction): mixed  $change  gets the locked one; sets attributes and `lines`, on both sides of a
     *                                               transfer, and does not save
     * @param  string  $action  for the activity log, `transaction.<action>`
     * @param  string|null  $what  a constant of TransactionHold, or null when it follows from what is different
     * @param  string|null  $by  the module that is doing this
     */
    public function change(string $id, Closure $change, string $action = 'updated', ?string $what = null, ?string $by = null): Transaction
    {
        return $this->together(function () use ($id, $change, $action, $what, $by): Transaction {
            $transaction = $this->lock([$id])[$id] ?? throw self::notFound($id);
            if (! $transaction->isWhollyVisibleTo((string) $this->context->userId())) {
                throw Refused::sideHidden();
            }
            if ($transaction->status === Transaction::VOID) {
                throw Refused::status($transaction);
            }

            $sides = self::sidesOf($transaction);
            $before = $sides->map(fn (Transaction $side) => [Effect::of($side), self::summary($side)])->all();
            $change($transaction);

            $isChanged = fn (Transaction $side, int $index): bool => $side->isDirty() || $before[$index][1] !== self::summary($side) || $side->lines->contains(fn (TransactionLine $line) => $line->isDirty());
            if ($sides->contains($isChanged)) {
                $this->holds->ensureAllowed($sides, $what ?? $this->kindOf($sides, $before), $by);
                foreach ($sides as $index => $side) {
                    if ($isChanged($side, $index)) {
                        $this->store($side, $action, $before[$index][0], $before[$index][1]);
                    }
                }
            }

            return $transaction;
        });
    }

    /**
     * Stores a new transaction, or the two sides of a new transfer.
     *
     * @param  non-empty-list<Transaction>  $sides  with their `lines`
     */
    public function add(array $sides): void
    {
        $this->together(function () use ($sides): void {
            foreach ($sides as $side) {
                $this->store($side, 'created', null, []);
            }
            if (count($sides) > 1) {
                foreach ($sides as $side) {
                    $side->setRelation('legs', new Collection($sides));
                }
            }
        });
    }

    /** Deletes a draft, both sides of a transfer. It is soft: its lines stay with it. */
    public function remove(string $id, ?string $by = null): void
    {
        $this->together(function () use ($id, $by): void {
            $transaction = $this->lock([$id])[$id] ?? throw self::notFound($id);
            if (! $transaction->isWhollyVisibleTo((string) $this->context->userId())) {
                throw Refused::sideHidden();
            }
            if ($transaction->status !== Transaction::DRAFT) {
                throw Refused::notADraft($transaction);
            }
            $sides = self::sidesOf($transaction);
            $this->holds->ensureAllowed($sides, TransactionHold::DELETE, $by);
            foreach ($sides as $side) {
                $this->activity->record('transaction.deleted', $side, self::description($side));
                $side->delete();
            }
        });
    }

    /**
     * Gives it exactly these tags, on both sides of a transfer.
     *
     * @param  Transaction  $transaction  from change() or add(), in the same transaction
     * @param  list<string>  $tagIds
     */
    public function tag(Transaction $transaction, array $tagIds, ?string $by = null): void
    {
        $now = $transaction->tags()->pluck('tags.id')->all();
        if (array_diff($now, $tagIds) === [] && array_diff($tagIds, $now) === []) {
            return;
        }
        $this->holds->ensureAllowed(self::sidesOf($transaction), TransactionHold::DETAILS, $by);
        foreach (self::sidesOf($transaction) as $side) {
            $this->syncTags->handle($side, $tagIds);
        }
    }

    /**
     * Both sides of a transfer, or the one there is.
     *
     * @return Collection<int, Transaction>
     */
    public static function sidesOf(Transaction $transaction): Collection
    {
        return $transaction->isTransfer() ? $transaction->legs->values() : new Collection([$transaction]);
    }

    /**
     * @param  list<array<string, mixed>>  $linesBefore
     */
    private function store(Transaction $transaction, string $action, ?Effect $before, array $linesBefore): void
    {
        $isNew = ! $transaction->exists;
        $was = $isNew ? null : $transaction->getRawOriginal('status');
        $lines = $transaction->lines;
        $transaction->search_key = SearchKey::of($transaction->description, array_values($lines->pluck('note')->all()));
        $transaction->fingerprint = Fingerprint::ofTransaction($transaction);

        if ($isNew) {
            $transaction->save();
            $this->activity->record("transaction.{$action}", $transaction, self::description($transaction));
        } else {
            $summary = self::summary($transaction);
            $this->record($transaction, "transaction.{$action}", $linesBefore === $summary ? [] : ['lines' => ['old' => $linesBefore, 'new' => $summary]]);
            // Also when only a line is different.
            $transaction->setUpdatedAt($transaction->freshTimestamp())->save();
        }
        $this->storeLines($transaction, $lines, $isNew);

        $after = Effect::of($transaction);
        if (! Effect::same($before, $after)) {
            $this->count($transaction, $before, $after);
        }
        if ($transaction->isPosted() && $was !== Transaction::POSTED) {
            event(new TransactionPosted($transaction->workspace_id, $transaction->id));
        }
        if ($transaction->status === Transaction::VOID) {
            event(new TransactionVoided($transaction->workspace_id, $transaction->id, wasPosted: $was === Transaction::POSTED));
        }
    }

    /**
     * @param  Collection<int, TransactionLine>  $lines
     */
    private function storeLines(Transaction $transaction, Collection $lines, bool $isNew): void
    {
        if (! $isNew) {
            // A new one has no id yet, and nothing is unequal to null.
            TransactionLine::query()->where('transaction_id', $transaction->id)->whereKeyNot(array_values(array_filter($lines->modelKeys())))->delete();
        }
        foreach ($lines as $line) {
            $line->transaction_id = $transaction->id;
            $line->save();
        }
    }

    private function count(Transaction $transaction, ?Effect $before, ?Effect $after): void
    {
        $isSame = $before !== null && $after !== null && $before->accountId === $after->accountId && $before->change->equals($after->change);
        if (! $isSame) {
            foreach (array_filter([$before === null ? null : [$before->accountId, $before->change->negated()], $after === null ? null : [$after->accountId, $after->change]]) as $move) {
                $this->moves[] = $move;
            }
        }
        $this->changes[] = new TransactionEffectChanged($transaction, $before, $after);
    }

    /** Moves the balances of everything that happened, and then tells the other modules about it. */
    private function settle(): void
    {
        // A listener that changes another transaction adds to both again.
        while ($this->moves !== [] || $this->changes !== []) {
            [$moves, $this->moves] = [$this->moves, []];
            [$changes, $this->changes] = [$this->changes, []];
            if ($moves !== []) {
                $this->balances->moveMany($moves);
            }
            foreach ($changes as $change) {
                event($change);
            }
        }
    }

    /**
     * An entry of the log is for everybody or for the owner, as the row is at that moment. So a row that turns private says
     * so first, and what else changes is for its owner; one that is shared is written down as the private row it was, and
     * the others only read that it is there.
     *
     * @param  array<string, mixed>  $more
     */
    private function record(Transaction $transaction, string $action, array $more): void
    {
        $changes = ActivityLogger::changes($transaction);
        $visibility = $changes['visibility'] ?? null;
        unset($changes['visibility'], $changes['owner_user_id']);
        $changes += $more;
        if ($visibility === null) {
            $this->activity->record($action, $transaction, $changes);

            return;
        }

        $asPrivate = (clone $transaction)->forceFill([
            'visibility' => Transaction::VISIBILITY_PRIVATE,
            'owner_user_id' => $transaction->owner_user_id ?? $transaction->getRawOriginal('owner_user_id'),
        ]);
        $this->activity->record($action, $asPrivate, $changes);
        $this->activity->record('transaction.visibility_changed', $transaction, ['visibility' => $visibility]);
    }

    /**
     * @param  Collection<int, Transaction>  $sides
     * @param  array<int, array{Effect|null, list<array<string, mixed>>}>  $before
     */
    private function kindOf(Collection $sides, array $before): string
    {
        $amounts = fn (array $lines): array => array_column($lines, 'amount');
        foreach ($sides as $index => $side) {
            if ($side->isDirty(['type', 'account_id', 'amount', 'currency', 'base_amount', 'fx_rate', 'occurred_on']) || $amounts($before[$index][1]) !== $amounts(self::summary($side))) {
                return TransactionHold::CHANGE;
            }
        }

        return TransactionHold::DETAILS;
    }

    /**
     * The lines as the activity log has them. Not their notes: those are in the transaction.
     *
     * @return list<array<string, mixed>>
     */
    private static function summary(Transaction $transaction): array
    {
        return array_values($transaction->lines->map(fn (TransactionLine $line): array => ['amount' => $line->amount, ...array_filter($line->only(['category_id', ...TransactionLine::DIMENSIONS]))])->all());
    }

    /**
     * What the log says about one that is new or gone. Never the other side of a transfer: that one may be private.
     *
     * @return array<string, mixed>
     */
    private static function description(Transaction $transaction): array
    {
        return [
            'type' => $transaction->type, 'direction' => $transaction->direction, 'status' => $transaction->status,
            'account_id' => $transaction->account_id, 'amount' => $transaction->amount->amount, 'currency' => $transaction->currency,
            'occurred_on' => $transaction->occurred_on, 'description' => $transaction->description, 'source' => $transaction->source,
        ];
    }

    /**
     * @return ModelNotFoundException<Transaction>
     */
    private static function notFound(string $id): ModelNotFoundException
    {
        /** @var ModelNotFoundException<Transaction> $missing */
        $missing = new ModelNotFoundException;

        return $missing->setModel(Transaction::class, [$id]);
    }
}
