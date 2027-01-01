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
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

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
    /** How many together() are running, one inside the other. Everything below is empty again when the first one ends. */
    private int $depth = 0;

    /**
     * What the balances have to move by before the transaction ends, and what the other modules hear then. An entry goes
     * when the savepoint it was made in is rolled back, whoever does that: see undoing().
     *
     * @var array<int, array{list<array{string, Money}>, TransactionEffectChanged}>
     */
    private array $noted = [];

    private int $next = 0;

    /**
     * The rows this holds `for update`, by workspace and id, as they are in the database: nobody else can change them, and
     * one that is changed here leaves the list. Only copies are given away.
     *
     * @var array<string, array<string, Transaction>>
     */
    private array $rows = [];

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
            $this->depth++;
            try {
                $result = $work();
                if ($this->depth === 1) {
                    $this->settle();
                }

                return $result;
            } finally {
                if (--$this->depth === 0) {
                    $this->noted = $this->rows = [];
                }
            }
        });
    }

    /**
     * Locks the transactions the acting member may see, with the other sides of transfers. What is not in the answer does
     * not exist for them.
     *
     * Inside together() a row is read once, until it is changed.
     *
     * @param  list<string>  $ids
     * @param  bool  $withTags  also reads and holds the tags of all of them, for who is going to change them
     * @return array<string, Transaction> by id, with `legs` and `lines`
     */
    public function lock(array $ids, bool $withTags = false): array
    {
        $workspaceId = $this->context->requireId('Changing a transaction');
        $userId = (string) $this->context->userId();
        $rows = $this->rows[$workspaceId] ?? [];
        $missing = array_values(array_filter($ids, fn (string $id) => ! isset($rows[$id])));
        if ($missing !== []) {
            $read = $this->read($missing, $userId, $withTags);
            $rows = [...$rows, ...$read];
            if ($this->depth > 0 && $read !== []) {
                $this->rows[$workspaceId] = $rows;
                // With its savepoint the locks go too.
                $this->undoing(fn () => $this->forget(array_keys($read)));
            }
        }

        $copies = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null || isset($copies[$id]) || ! $row->isVisibleTo($userId)) {
                continue;
            }
            $sides = self::sidesOf($row)->map(function (Transaction $side): Transaction {
                $copy = clone $side;

                return $copy->setRelation('lines', $side->lines->map(fn (TransactionLine $line) => clone $line));
            });
            foreach ($sides as $side) {
                $copies[$side->id] = $side->isTransfer() ? $side->setRelation('legs', $sides) : $side;
            }
        }

        return array_filter($copies, fn (Transaction $copy, string $id) => in_array($id, $ids, true) && $copy->isVisibleTo($userId), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Forgets rows that something else than this class has changed or given back.
     *
     * @internal
     *
     * @param  list<string>|null  $ids  null for all
     */
    public function forget(?array $ids = null): void
    {
        $this->rows = $ids === null ? [] : array_map(fn (array $rows) => array_diff_key($rows, array_flip($ids)), $this->rows);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Transaction> locked, with both sides of transfers, whoever may see them
     */
    private function read(array $ids, string $userId, bool $withTags): array
    {
        return RowsMoved::retry(function () use ($ids, $userId, $withTags): array {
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
            // A tag that is held stays: deleting it waits, and does not lock its links before it.
            $rows->load(['lines', ...($withTags ? ['tags' => fn (Relation $tags) => $tags->getQuery()->lock('for key share of "tags"')] : [])]);

            foreach ($rows->whereNotNull('transfer_group_id')->groupBy('transfer_group_id') as $sides) {
                foreach ($sides as $side) {
                    $side->setRelation('legs', $sides);
                }
            }

            return $rows->keyBy('id')->all();
        });
    }

    /**
     * Changes a transaction, or both sides of a transfer.
     *
     * @param  Closure(Transaction): void  $change  gets the locked one; sets attributes and `lines`, on both sides of a
     *                                              transfer, and does not save
     * @param  string|null  $what  a constant of TransactionHold, or null when it follows from what is different
     * @param  string|null  $by  the module that is doing this
     * @param  bool  $withoutActor  see ActivityLogger::record
     */
    public function change(string $id, Closure $change, ?string $what = null, ?string $by = null, bool $withoutActor = false): Transaction
    {
        return $this->together(function () use ($id, $change, $what, $by, $withoutActor): Transaction {
            $transaction = $this->lock([$id])[$id] ?? throw self::notFound($id);
            if (! $transaction->isWhollyVisibleTo((string) $this->context->userId())) {
                throw Refused::sideHidden();
            }
            if ($transaction->status === Transaction::VOID) {
                throw Refused::status($transaction);
            }

            $sides = self::sidesOf($transaction);
            $before = $sides->map(fn (Transaction $side) => [Effect::of($side), self::summary($side), array_values($side->lines->modelKeys())])->all();
            $change($transaction);

            $isChanged = fn (Transaction $side, int $index): bool => $side->isDirty() || $before[$index][1] !== self::summary($side) || $side->lines->contains(fn (TransactionLine $line) => $line->isDirty());
            $changed = $sides->filter($isChanged);
            if ($what !== null || $changed->isNotEmpty()) {
                $this->holds->ensureAllowed($sides, $what ?? $this->kindOf($sides, $before), $by);
            }
            if ($changed->isNotEmpty()) {
                $this->forget(array_values($sides->modelKeys()));
                $isHalfHidden = self::isHalfHidden($sides);
                foreach ($changed as $index => $side) {
                    $this->store($side, $before[$index], $isHalfHidden, $withoutActor);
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
                $this->store($side);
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
            $this->forget(array_values($sides->modelKeys()));
            foreach ($sides as $side) {
                $this->activity->record('transaction.deleted', $side, self::description($side));
                $side->delete();
            }
        });
    }

    /**
     * Gives it exactly these tags, on both sides of a transfer. For one that is being shared call it before the row is
     * stored: which tags it had is written down for its owner then.
     *
     * @param  Transaction  $transaction  from change(), also inside its closure, or add(), in the same transaction
     * @param  list<string>  $tagIds
     */
    public function tag(Transaction $transaction, array $tagIds, ?string $by = null): void
    {
        $now = $transaction->relationLoaded('tags') ? $transaction->tags->modelKeys() : $transaction->tags()->pluck('tags.id')->all();
        if (array_diff($now, $tagIds) === [] && array_diff($tagIds, $now) === []) {
            return;
        }
        $sides = self::sidesOf($transaction);
        $this->holds->ensureAllowed($sides, TransactionHold::DETAILS, $by);
        $this->forget(array_values($sides->modelKeys()));
        foreach ($sides as $side) {
            $side->setRelation('tags', $this->syncTags->handle(self::isBeingShared($side) ? self::asPrivate($side) : $side, $tagIds));
        }
    }

    /** Whether it is private in the database and shared as it is here, not stored yet. */
    public static function isBeingShared(Transaction $transaction): bool
    {
        return $transaction->exists && $transaction->getRawOriginal('visibility') === Transaction::VISIBILITY_PRIVATE && ! $transaction->isPrivate();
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
     * @param  array{Effect|null, list<array<string, mixed>>, list<string>}  $was  what it counted for, its lines as in
     *                                                                             summary() and their ids
     * @param  bool  $isHalfHidden  one side of a transfer whose other side somebody does not see
     */
    private function store(Transaction $transaction, array $was = [null, [], []], bool $isHalfHidden = false, bool $withoutActor = false): void
    {
        [$before, $linesBefore, $lineIds] = $was;
        $isNew = ! $transaction->exists;
        $status = $isNew ? null : $transaction->getRawOriginal('status');
        $lines = $transaction->lines;
        $transaction->search_key = SearchKey::of($transaction->description, array_values($lines->pluck('note')->all()));
        $transaction->fingerprint = Fingerprint::ofTransaction($transaction);

        if ($isNew) {
            $transaction->save();
            $this->activity->record('transaction.created', $transaction, self::description($transaction));
        } else {
            $summary = self::summary($transaction);
            $action = $status === $transaction->status ? 'updated' : [Transaction::PENDING => 'submitted', Transaction::POSTED => 'posted', Transaction::VOID => 'voided'][$transaction->status];
            $this->record($transaction, "transaction.{$action}", $linesBefore === $summary ? [] : ['lines' => ['old' => $linesBefore, 'new' => $summary]], $isHalfHidden, $withoutActor);
            // Also when only a line is different.
            $transaction->setUpdatedAt($transaction->freshTimestamp())->save();
        }
        $this->storeLines($transaction, $lines, $lineIds);

        $after = Effect::of($transaction);
        if (! Effect::same($before, $after)) {
            $this->count($transaction, $before, $after);
        }
        if ($transaction->isPosted() && $status !== Transaction::POSTED) {
            event(new TransactionPosted($transaction->workspace_id, $transaction->id));
        }
        if ($transaction->status === Transaction::VOID) {
            event(new TransactionVoided($transaction->workspace_id, $transaction->id, wasPosted: $status === Transaction::POSTED));
        }
    }

    /**
     * @param  Collection<int, TransactionLine>  $lines
     * @param  list<string>  $idsBefore
     */
    private function storeLines(Transaction $transaction, Collection $lines, array $idsBefore): void
    {
        $gone = array_values(array_diff($idsBefore, $lines->modelKeys()));
        if ($gone !== []) {
            TransactionLine::query()->where('transaction_id', $transaction->id)->whereKey($gone)->delete();
        }
        foreach ($lines as $line) {
            $line->transaction_id = $transaction->id;
            $line->save();
        }
    }

    private function count(Transaction $transaction, ?Effect $before, ?Effect $after): void
    {
        $isSame = $before !== null && $after !== null && $before->accountId === $after->accountId && $before->change->equals($after->change);
        $moves = $isSame ? [] : array_values(array_filter([$before === null ? null : [$before->accountId, $before->change->negated()], $after === null ? null : [$after->accountId, $after->change]]));

        $key = $this->next++;
        $this->noted[$key] = [$moves, new TransactionEffectChanged($transaction, $before, $after)];
        $this->undoing(function () use ($key): void {
            unset($this->noted[$key]);
        });
    }

    /**
     * Runs this when what is written now is taken back: by a rollback of the savepoint that is open, or of one around it
     * later on. Callers and listeners open savepoints of their own, catch what goes wrong in them and go on.
     *
     * @param  Closure(): mixed  $callback
     */
    private function undoing(Closure $callback): void
    {
        DB::afterRollBack($callback);
    }

    /** Moves the balances of everything that happened, and then tells the other modules about it. */
    private function settle(): void
    {
        // A listener that changes another transaction adds to both again.
        while ($this->noted !== []) {
            [$noted, $this->noted] = [$this->noted, []];
            $moves = array_merge(...array_column($noted, 0));
            if ($moves !== []) {
                $this->balances->moveMany($moves);
            }
            foreach (array_column($noted, 1) as $change) {
                event($change);
            }
        }
    }

    /**
     * An entry of the log is for everybody or for the owner, as the row is at that moment. So a row that turns private says
     * so first, and what else changes is for its owner; one that is shared is written down as the private row it was, and
     * the others only read that it is there.
     *
     * What a transfer is worth can be the amount on its other side, so it is left out where that one is not everybody's.
     *
     * @param  array<string, mixed>  $more
     */
    private function record(Transaction $transaction, string $action, array $more, bool $isHalfHidden, bool $withoutActor): void
    {
        $changes = Arr::except(ActivityLogger::changes($transaction), $isHalfHidden ? ['base_amount', 'fx_rate'] : []);
        $visibility = $changes['visibility'] ?? null;
        unset($changes['visibility'], $changes['owner_user_id']);
        $changes += $more;
        if ($visibility === null) {
            $this->activity->record($action, $transaction, $changes, withoutActor: $withoutActor);

            return;
        }

        $this->activity->record($action, self::asPrivate($transaction), $changes, withoutActor: $withoutActor);
        $this->activity->record('transaction.visibility_changed', $transaction, ['visibility' => $visibility], withoutActor: $withoutActor);
    }

    /** A copy for the log, as the private row that it is still or already. */
    private static function asPrivate(Transaction $transaction): Transaction
    {
        return (clone $transaction)->forceFill([
            'visibility' => Transaction::VISIBILITY_PRIVATE,
            'owner_user_id' => $transaction->owner_user_id ?? $transaction->getRawOriginal('owner_user_id'),
        ]);
    }

    /**
     * Whether the two sides of a transfer are for different people, before this change or after it.
     *
     * @param  Collection<int, Transaction>  $sides
     */
    private static function isHalfHidden(Collection $sides): bool
    {
        $readers = fn (Closure $of): int => $sides->map(fn (Transaction $side) => [$of($side, 'visibility'), $of($side, 'owner_user_id')])->unique()->count();

        return $readers(fn (Transaction $side, string $column) => $side->getRawOriginal($column)) > 1 || $readers(fn (Transaction $side, string $column) => $side->getAttribute($column)) > 1;
    }

    /**
     * @param  Collection<int, Transaction>  $sides
     * @param  array<int, array{Effect|null, list<array<string, mixed>>, list<string>}>  $before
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
