<?php

namespace App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Policies;

class NotePolicy
{
    public function view(): bool
    {
        return true;
    }
}
