<?php

namespace App\Modules\Invoicing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `invoice.paid` (docs/01-architecture.md §16): the last part of an invoice is paid. It can be raised again after a payment was taken back.
 * Raised after the commit, with ids only: a listener asks for the invoice itself, in the workspace named here.
 */
final readonly class InvoicePaid implements ShouldDispatchAfterCommit
{
    public const string NAME = 'invoice.paid';

    public function __construct(public string $workspaceId, public string $invoiceId) {}
}
