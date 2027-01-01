<?php

namespace App\Modules\SharedExpenses\Support;

use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Contacts\Actions\ChangeModuleDue;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Models\Share;
use App\Modules\SharedExpenses\Models\SharedExpense;
use Closure;

/**
 * The shares of an expense with their dues. Call it after TransactionBook::together() and inside the same database transaction:
 * the dues come last, and the transaction that is still locked keeps everybody else away from the split.
 *
 * The dues are everybody's, so the log does not say who made them when the expense is from a private account.
 *
 * @phpstan-import-type PlannedShare from Division
 */
final class ShareBook
{
    public function __construct(
        private readonly CreateModuleDue $create,
        private readonly ChangeModuleDue $change,
        private readonly CancelModuleDue $cancel,
    ) {}

    /**
     * Makes the dues say what the split says. A contact who had a share keeps the due.
     *
     * @param  non-empty-list<PlannedShare>|null  $plan  the shares from now on, or null when they stay as they are
     */
    public function write(SharedExpense $split, ?array $plan): void
    {
        $dues = $this->duesOf($split);
        $currency = $split->total()->currency;
        $isPrivate = $split->isPrivate();
        $about = ['title' => $split->title, 'due_on' => $split->due_on];
        if ($plan === null) {
            foreach ($dues as $due) {
                $this->change->handle($due, $about, $isPrivate);
            }

            return;
        }

        $left = array_column($plan, 'contact_id');
        $this->cancelDues(array_filter($dues, fn (string $contactId): bool => ! in_array($contactId, $left, true), ARRAY_FILTER_USE_KEY), $isPrivate);
        $split->shares()->delete();
        foreach ($plan as $index => $share) {
            $contactId = $share['contact_id'];
            $amount = Money::of($share['amount'], $currency);
            $due = match (true) {
                $contactId === null => null,
                isset($dues[$contactId]) => self::onShare(fn (): Due => $this->change->handle($dues[$contactId], [...$about, 'amount' => $amount], $isPrivate), Division::field($index, $split->split_method)),
                default => $this->create->handle(Due::SHARED_EXPENSE, $split, $contactId, Due::RECEIVABLE, $split->title, $amount, $split->due_on, withoutActor: $isPrivate),
            };
            Share::query()->create([...$share, 'shared_expense_id' => $split->id, 'position' => $index, 'due_id' => $due?->id]);
        }
        $split->unsetRelation('shares');
    }

    /**
     * @return array<string, Due> by contact
     */
    public function duesOf(SharedExpense $split): array
    {
        $dues = [];
        foreach ($split->shares as $share) {
            if ($share->contact_id !== null && $share->due !== null) {
                $dues[$share->contact_id] = $share->due;
            }
        }

        return $dues;
    }

    /**
     * @param  array<string, Due>  $dues  by contact
     */
    public function cancelDues(array $dues, bool $isPrivate): void
    {
        foreach ($dues as $contactId => $due) {
            try {
                $this->cancel->handle($due, $isPrivate);
            } catch (ApiException $e) {
                throw $e->errorCode === 'due_has_payments' ? Refused::hasPaid($contactId) : $e;
            }
        }
    }

    /**
     * What Contacts says about the amount of a due is about the share.
     *
     * @param  Closure(): Due  $change
     */
    private static function onShare(Closure $change, string $field): Due
    {
        try {
            return $change();
        } catch (ApiException $e) {
            $message = $e->details['fields']['amount'] ?? null;

            throw $message === null ? $e : ApiException::unprocessable('validation_failed', details: ['fields' => [$field => $message]]);
        }
    }
}
