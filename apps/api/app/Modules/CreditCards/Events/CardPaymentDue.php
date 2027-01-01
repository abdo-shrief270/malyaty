<?php

namespace App\Modules\CreditCards\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `card.payment_due`: a statement has to be paid within three days, and something of it is left. Once for each statement, after the commit,
 * with ids only.
 *
 * Tell only those who see the account of the statement (`Account::visibleTo`: everybody, or the owner of a private one) and may
 * `credit_cards.view`. Look again whether something is left: it can be paid by then.
 */
final readonly class CardPaymentDue implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $statementId) {}
}
