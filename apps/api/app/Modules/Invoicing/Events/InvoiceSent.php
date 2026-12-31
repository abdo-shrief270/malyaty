<?php

namespace App\Modules\Invoicing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `invoice.sent` (docs/01-architecture.md §16): an invoice was issued. It says nothing about an email.
 * Raised after the commit, with ids only: a listener asks for the invoice itself, in the workspace named here.
 */
final readonly class InvoiceSent implements ShouldDispatchAfterCommit
{
    public const string NAME = 'invoice.sent';

    public function __construct(public string $workspaceId, public string $invoiceId) {}
}
