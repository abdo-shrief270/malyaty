<?php

namespace App\Modules\Contacts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `due.created` (docs/01-architecture.md §16): money is owed, whoever noted it. Raised after the commit, with ids only:
 * a listener asks for the due itself, in the workspace named here.
 */
final readonly class DueCreated implements ShouldDispatchAfterCommit
{
    public const string NAME = 'due.created';

    public function __construct(
        public string $workspaceId,
        public string $dueId,
        public string $contactId,
        public string $kind,
        public string $direction,
    ) {}
}
