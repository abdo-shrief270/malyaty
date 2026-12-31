<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Contacts\Models\Due;

/** `dues_payable`: what the workspace owes others. */
final class DuesPayable extends OpenDues
{
    protected function direction(): string
    {
        return Due::PAYABLE;
    }
}
