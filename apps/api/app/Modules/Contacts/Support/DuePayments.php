<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Actions\ChangeSettledAmount;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;

/**
 * The one place where `due_payments` is written, and the one way a payment gets into `settled_amount`: count() adds up
 * the posted payments of a due while it is locked, and moves the settled amount by the difference. Whoever makes a payment
 * count or stop counting calls it afterwards, and calling it once more changes nothing.
 *
 * Lock order: everything a transaction locks (README.md of Transactions), then the row of the payment, then the dues. A due
 * is therefore read without a lock before its payment is recorded, and looked at again under the lock: confirm().
 */
final class DuePayments
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly DueBook $dues,
        private readonly ChangeSettledAmount $changeSettledAmount,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * What a payment of this due comes to, or why there can be none, as far as one can tell before the due is locked.
     *
     * @param  Money|null  $amount  null for all that is left
     */
    public function amountFor(Due $due, ?Money $amount): Money
    {
        if ($due->status === Due::CANCELLED) {
            throw self::cancelled();
        }
        if ($amount !== null && $amount->currency !== $due->currency) {
            throw ApiException::unprocessable('due_currency_mismatch', __('contacts::errors.due_currency_mismatch', ['currency' => $due->currency]), ['currency' => $due->currency]);
        }
        $left = $due->unpaid();
        if ($left->isZero() || ($amount !== null && $amount->compare($left) > 0)) {
            throw self::overSettled($left);
        }

        return $amount ?? $left;
    }

    /**
     * Ties the transaction to the due. Call it before the transaction counts, or confirm() after it.
     *
     * @param  bool  $gaveCategory  the transaction was there without a category, and has one because of this payment
     */
    public function add(Due $due, Transaction $transaction, Money $amount, ?string $id = null, bool $gaveCategory = false): DuePayment
    {
        $payment = DuePayment::query()->create([
            ...($id === null ? [] : ['id' => $id]),
            'due_id' => $due->id,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'gave_category' => $gaveCategory,
            'created_by' => $this->context->userId(),
        ]);
        $this->log('due.payment_added', $payment, $transaction);

        return $payment;
    }

    /**
     * Without counting: the caller does that, except for a draft that is deleted, which never counted.
     *
     * @param  Transaction  $transaction  that of the payment, deleted or not
     */
    public function remove(DuePayment $payment, Transaction $transaction): void
    {
        $this->log('due.payment_removed', $payment, $transaction);
        $payment->delete();
    }

    /**
     * Looks again, now that the due is locked, whether it still is the one the payment was made for.
     *
     * @param  Due  $asRead  as it was when the transaction was recorded
     * @param  bool  $isRest  the payment was meant to be all that is left
     */
    public function confirm(Due $asRead, DuePayment $payment, bool $isRest = false): void
    {
        $this->count([$asRead->id], $payment->transaction);

        $due = Due::query()->findOrFail($asRead->id);
        if ($due->contact_id !== $asRead->contact_id || $due->direction !== $asRead->direction || ($isRest && ! $due->unpaid()->isZero())) {
            throw self::changed();
        }
    }

    /**
     * Brings the settled amount of these dues in line with their payments.
     *
     * @param  array<string>  $dueIds
     * @param  Transaction  $transaction  whose payments changed: what is refused is refused to them
     */
    public function count(array $dueIds, Transaction $transaction): void
    {
        if ($dueIds === []) {
            return;
        }
        $dueIds = array_unique($dueIds);
        sort($dueIds);

        $this->dues->takeTurn();
        foreach ($dueIds as $dueId) {
            $due = Due::query()->lock('for no key update')->find($dueId);
            if ($due === null) {
                // Deleted, which it could be only without a payment that stands.
                continue;
            }
            // Read after the lock: whoever changed one of them before us had to have it, too.
            $payments = $due->payments()->with('transaction')->get();
            $standing = $payments->filter(fn (DuePayment $payment) => $payment->stands());
            if ($standing->isNotEmpty()) {
                $this->ensureFits($due, $standing, $transaction->id);
            }
            $change = self::sum($standing->filter(fn (DuePayment $payment) => $payment->transaction->isPosted())) - $due->settled->amount;
            if ($change !== 0) {
                $this->changeSettledAmount->handle($due, Money::of($change, $due->currency), $this->isPrivateChange($change, $payments, $transaction));
            }
        }
    }

    /**
     * Whether the entry about this change would tell everybody who paid from a private account. Many that are posted or voided
     * as one are all counted with the first of them, so there the others are looked at, too.
     *
     * @param  Collection<int, DuePayment>  $payments
     */
    private function isPrivateChange(int $change, Collection $payments, Transaction $transaction): bool
    {
        if ($this->isOwnPrivate($transaction)) {
            return true;
        }
        $own = $payments->firstWhere('transaction_id', $transaction->id);

        return $own !== null && abs($change) !== $own->amount->amount && $payments->contains(fn (DuePayment $payment) => $this->isOwnPrivate($payment->transaction));
    }

    /** Only its owner posts, voids or links a private transaction. Somebody else can take its payment off, and is named. */
    private function isOwnPrivate(Transaction $transaction): bool
    {
        return $transaction->isPrivate() && $transaction->owner_user_id === $this->context->userId();
    }

    /**
     * @param  Collection<int, DuePayment>  $standing
     */
    private function ensureFits(Due $due, Collection $standing, string $transactionId): void
    {
        if ($due->status === Due::CANCELLED) {
            throw self::cancelled();
        }
        if ($standing->contains(fn (DuePayment $payment) => $payment->currency !== $due->currency)) {
            throw self::changed();
        }
        if (self::sum($standing) > $due->amount->amount) {
            $others = $standing->filter(fn (DuePayment $payment) => $payment->transaction_id !== $transactionId);

            throw self::overSettled(Money::of($due->amount->amount - self::sum($others), $due->currency));
        }
    }

    /**
     * @param  Collection<int, DuePayment>  $payments
     */
    private static function sum(Collection $payments): int
    {
        return (int) $payments->sum(fn (DuePayment $payment): int => $payment->amount->amount);
    }

    /**
     * Everybody who sees the due reads this, so it says nothing about the transaction, which may be private, nor who the
     * owner of a private one is.
     */
    private function log(string $action, DuePayment $payment, Transaction $transaction): void
    {
        $due = Due::query()->findOrFail($payment->due_id);
        $this->activity->record(
            $action, $due, ['payment_id' => $payment->id, 'amount' => $payment->amount->amount, 'currency' => $payment->currency],
            withoutActor: $this->isOwnPrivate($transaction),
        );
    }

    private static function overSettled(Money $left): ApiException
    {
        return ApiException::conflict('due_over_settled', __('contacts::errors.'.($left->isZero() ? 'due_nothing_left' : 'due_over_settled')), ['remaining' => $left->toArray()]);
    }

    private static function cancelled(): ApiException
    {
        return ApiException::conflict('due_cancelled', __('contacts::errors.due_cancelled'));
    }

    private static function changed(): ApiException
    {
        return ApiException::conflict('due_changed', __('contacts::errors.due_changed'));
    }
}
