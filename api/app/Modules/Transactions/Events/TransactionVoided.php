<?php

namespace App\Modules\Transactions\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `transaction.voided` (docs/01-architecture.md §16): a posted transaction was cancelled, or a pending one refused. Once for
 * each side of a transfer. Raised after the commit, with ids only, as TransactionPosted.
 */
final readonly class TransactionVoided implements ShouldDispatchAfterCommit
{
    public const string NAME = 'transaction.voided';

    /**
     * @param  bool  $wasPosted  false for a pending one, which never was in the balance
     */
    public function __construct(public string $workspaceId, public string $transactionId, public bool $wasPosted) {}
}
