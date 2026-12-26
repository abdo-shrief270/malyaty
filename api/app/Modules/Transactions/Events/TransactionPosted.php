<?php

namespace App\Modules\Transactions\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `transaction.posted` (docs/01-architecture.md §16): a transaction is in the balance now, new or after it waited. Once for
 * each side of a transfer, and once in its life. Raised after the commit, with ids only: a listener asks for the
 * transaction itself, in the workspace named here, and looks at its `visibility` before it tells anybody.
 */
final readonly class TransactionPosted implements ShouldDispatchAfterCommit
{
    public const string NAME = 'transaction.posted';

    public function __construct(public string $workspaceId, public string $transactionId) {}
}
