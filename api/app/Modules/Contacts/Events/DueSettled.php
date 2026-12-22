<?php

namespace App\Modules\Contacts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `due.settled` (docs/01-architecture.md §16): nothing is left to pay, because the last part was paid or because the
 * amount was lowered to what was paid. Not raised for a part, nor for a cancelled due. Raised again when a payment is
 * taken back and the due is settled another time. After the commit, with ids only.
 */
final readonly class DueSettled implements ShouldDispatchAfterCommit
{
    public const string NAME = 'due.settled';

    public function __construct(
        public string $workspaceId,
        public string $dueId,
        public string $contactId,
        public string $kind,
        public string $direction,
    ) {}
}
