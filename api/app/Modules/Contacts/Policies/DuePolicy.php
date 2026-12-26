<?php

namespace App\Modules\Contacts\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/**
 * The same rule with keys of their own. It answers for the member's rights only, also for a due that another module
 * made: `update` decides about its attachments too, and a vendor bill has some. That such a due is not changed here is
 * said by Support\DueBook, with a code of its own.
 */
final class DuePolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'dues';
    }
}
