<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Events\DueCreated;
use App\Modules\Contacts\Events\DueSettled;
use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The one place where dues are written. It locks the due, keeps the rules between amount, settled amount and status,
 * writes the activity log and raises the events; what is changed is the business of the Actions that call it. What the
 * payments of a due come to is counted by DuePayments, which goes through here too.
 */
final class DueBook
{
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private readonly Currencies $currencies,
        private readonly ActivityLogger $activity,
        private readonly WorkspaceContext $context,
        private readonly PrivateMoney $privateMoney,
        private readonly DueHolds $holds,
    ) {}

    /**
     * Whoever is going to lock a due takes turns with all others in the workspace first, until the transaction ends.
     *
     * Many transactions can be voided as one, and each tells its dues when its turn comes, in an order nobody chose. Two of
     * those with the same dues would wait for each other for good if the dues were all that is locked.
     */
    public function takeTurn(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['dues:'.$this->context->requireId('Changing dues')]);
    }

    /**
     * Inside the transaction that holds the contact.
     *
     * @param  bool  $withoutActor  as in change()
     */
    public function add(Due $due, bool $withoutActor = false): Due
    {
        $this->ensureAmountIsRight($due);
        PrivateQuery::run(fn () => $due->save());

        $this->activity->record('due.created', $due, [
            'contact_id' => $due->contact_id, 'direction' => $due->direction, 'kind' => $due->kind, 'title' => $due->title,
            'amount' => $due->amount->amount, 'currency' => $due->currency, 'due_on' => $due->due_on,
        ], withoutActor: $withoutActor);
        event(new DueCreated($due->workspace_id, $due->id, $due->contact_id, $due->kind, $due->direction));

        return $due;
    }

    /**
     * Changes a due. Two at once take turns, and the second decides on what the first left behind.
     *
     * The lock is `for no key update`: a row that points at the due (`due_payments`) may be written before or at the
     * same time, and two payments at once do not wait for each other in a circle.
     *
     * @param  Closure(Due): mixed  $change  gets the locked due; sets attributes and does not save
     * @param  bool  $withoutActor  the activity log does not say who did it, see DuePayments. It never does for PrivateMoney
     */
    public function change(string $dueId, Closure $change, bool $withoutActor = false): Due
    {
        return DB::transaction(function () use ($dueId, $change, $withoutActor): Due {
            $this->takeTurn();
            $due = self::locked($dueId);
            $before = ['status' => $due->status, 'settled' => $due->settled->amount];
            $change($due);

            if ($due->isDirty(['contact_id', 'direction', 'currency']) && ($before['settled'] > 0 || ! $due->waiting()->isZero())) {
                throw self::hasPayments();
            }
            $this->ensureAmountIsRight($due);
            $due->status = $this->statusOf($due);
            if (! $due->isDirty()) {
                return $due;
            }

            $changes = ActivityLogger::changes($due);
            if ($due->isDirty('notes')) {
                $changes['also_changed'] = ['notes'];
            }
            PrivateQuery::run(fn () => $due->unsetRelation('contact')->save());
            $this->activity->record('due.updated', $due, $changes, withoutActor: $withoutActor || $this->privateMoney->isBehind($due));
            if ($due->settled->amount !== $before['settled']) {
                event(new DueSettledAmountChanged($due));
            }
            if ($due->status === Due::SETTLED && $before['status'] !== Due::SETTLED) {
                event(new DueSettled($due->workspace_id, $due->id, $due->contact_id, $due->kind, $due->direction));
            }

            return $due;
        });
    }

    /**
     * Takes the turn, and then the lock a deletion needs, inside the transaction of the caller. Whoever writes a payment of
     * the due or adds a file to it holds the row against that lock, and may be waiting for something before they take their
     * turn: they would wait for us and we for them. So this one does not wait.
     *
     * @throws ApiException `409 due_busy`
     */
    public function lockToDelete(string $dueId): void
    {
        $this->takeTurn();
        try {
            // In a savepoint, so the transaction of the caller survives the refusal.
            DB::transaction(fn () => Due::query()->lock('for update nowait')->findOrFail($dueId));
        } catch (QueryException $e) {
            throw $e->getCode() === self::LOCK_NOT_AVAILABLE ? ApiException::conflict('due_busy', __('contacts::errors.due_busy')) : $e;
        }
    }

    public function remove(string $dueId): void
    {
        DB::transaction(function () use ($dueId): void {
            $this->takeTurn();
            $due = self::locked($dueId);
            if ($due->hasStandingPayments()) {
                throw self::hasPayments();
            }
            $this->holds->ensureFree($due);
            $this->activity->record('due.deleted', $due, [
                'contact_id' => $due->contact_id, 'direction' => $due->direction, 'kind' => $due->kind, 'title' => $due->title,
                'amount' => $due->amount->amount, 'currency' => $due->currency,
            ], withoutActor: $this->privateMoney->isBehind($due));
            $due->delete();
        });
    }

    /** A due that a record of another module made is changed there, or the two would no longer say the same. */
    public static function ensureHasNoOrigin(Due $due): void
    {
        if ($due->hasOrigin()) {
            throw ApiException::conflict('due_has_origin', __('contacts::errors.due_has_origin'), ['origin_type' => $due->origin_type]);
        }
    }

    public static function hasPayments(): ApiException
    {
        return ApiException::conflict('due_has_payments', __('contacts::errors.due_has_payments'));
    }

    private static function locked(string $dueId): Due
    {
        return Due::query()->lock('for no key update')->findOrFail($dueId);
    }

    private function ensureAmountIsRight(Due $due): void
    {
        $amount = $due->amount;
        if ($due->exists && ! $due->isDirty(['amount', 'currency'])) {
            return;
        }
        if (! $amount->isPositive() || $amount->amount > Due::MAX_AMOUNT) {
            throw Invalid::field('amount', 'amount_out_of_range');
        }
        // Refuses a code that is no currency.
        $this->currencies->minorUnit($amount->currency);
        // What waits is going to be settled, so there has to be room for it.
        if ($due->exists && $amount->compare($due->settled->plus($due->waiting())) < 0) {
            throw Invalid::field('amount', 'amount_below_settled');
        }
    }

    private function statusOf(Due $due): string
    {
        $settled = $due->settled;
        if ($due->status === Due::CANCELLED) {
            return $due->hasStandingPayments() ? throw self::hasPayments() : Due::CANCELLED;
        }

        return match (true) {
            $settled->isZero() => Due::OPEN,
            $settled->compare($due->amount) < 0 => Due::PARTIAL,
            default => Due::SETTLED,
        };
    }
}
