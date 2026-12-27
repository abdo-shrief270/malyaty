<?php

namespace App\Modules\Transactions\Events;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Effect;

/**
 * What a transaction counts for is different now: it was posted (`$before` is null), voided (`$after` is null), or changed
 * while posted. Once for each side of a transfer. A new description or other tags change nothing that counts.
 *
 * For a module that keeps something in step with posted transactions. Raised inside the database transaction, after the
 * rows are stored and the balances moved, while both are still locked. So a listener
 *
 * - must not be queued: an exception undoes the whole change, for the person too;
 * - may read anything and write rows of its own module;
 * - reaches private transactions too, and must not show others what it learns from one;
 * - should not record or change other transactions: their accounts would be locked after these, and two such changes at
 *   once can block each other. Do that in the Action that starts it all, with TransactionBook::together().
 *
 * For what only has to be told (a webhook, a notification), use TransactionPosted and TransactionVoided.
 */
final readonly class TransactionEffectChanged
{
    public function __construct(public Transaction $transaction, public ?Effect $before, public ?Effect $after) {}
}
