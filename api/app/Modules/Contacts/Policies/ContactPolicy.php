<?php

namespace App\Modules\Contacts\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** One shared list: a member changes the contacts they made, everybody else's need `contacts.manage`. */
final class ContactPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'contacts';
    }
}
