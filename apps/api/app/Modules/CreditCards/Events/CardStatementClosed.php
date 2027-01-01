<?php

namespace App\Modules\CreditCards\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `card.statement_closed`: the statement day of a card has come. Once for each statement, after the commit, with ids only. Not for days that were
 * caught up on once their day to pay had passed, nor for the one that is closed when the settings are saved.
 *
 * Tell only those who see the account of the statement (`Account::visibleTo`: everybody, or the owner of a private one) and may
 * `credit_cards.view`. What it came to is in Support\StatementState, and what is recorded for that day later is still added to it.
 */
final readonly class CardStatementClosed implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $statementId) {}
}
