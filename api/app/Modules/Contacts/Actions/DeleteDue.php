<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;

/** Deletes a due that was noted by mistake: nothing is settled, and no other module made it. */
final class DeleteDue
{
    public function __construct(private readonly DueBook $dues) {}

    public function handle(Due $due): void
    {
        DueBook::ensureHasNoOrigin($due);
        $this->dues->remove($due->id);
    }
}
