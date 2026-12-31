<?php

namespace App\Modules\Scheduled\Policies;

use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Whoever may change the item decides about each of its days. For a transaction that waits it takes the right to it as well,
 * except that one the member does not see is left to the Actions, which say so.
 */
final class ScheduledOccurrencePolicy
{
    public function confirm(Authenticatable $user, ScheduledOccurrence $occurrence): bool
    {
        return $this->skip($user, $occurrence, 'update') && Gate::forUser($user)->allows('create', Transaction::class);
    }

    public function skip(Authenticatable $user, ScheduledOccurrence $occurrence, string $ability = 'delete'): bool
    {
        $transaction = $occurrence->isOpen() ? $occurrence->transaction : null;

        return Gate::forUser($user)->allows('update', $occurrence->item)
            && ($transaction === null || ! $transaction->isVisibleTo($user) || Gate::forUser($user)->allows($ability, $transaction));
    }

    public function reopen(Authenticatable $user, ScheduledOccurrence $occurrence): bool
    {
        return Gate::forUser($user)->allows('update', $occurrence->item);
    }
}
