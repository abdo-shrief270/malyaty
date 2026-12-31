<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Contacts\Models\Due;

/** `dues_receivable`: what others owe the workspace. */
final class DuesReceivable extends OpenDues
{
    protected function direction(): string
    {
        return Due::RECEIVABLE;
    }
}
