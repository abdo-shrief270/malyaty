<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;

/** For the module that made the due: takes CancelModuleDue back. A due that is not cancelled stays as it is. */
final class ReopenModuleDue
{
    public function __construct(private readonly DueBook $dues) {}

    public function handle(Due $due): Due
    {
        // DueBook derives the status again from what is settled.
        return $this->dues->change($due->id, fn (Due $due) => $due->status = Due::OPEN);
    }
}
