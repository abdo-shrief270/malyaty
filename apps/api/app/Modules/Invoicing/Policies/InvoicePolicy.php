<?php

namespace App\Modules\Invoicing\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** The member's rights only. What the status of an invoice allows is said by the Actions, with codes of their own. */
final class InvoicePolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'invoicing';
    }
}
