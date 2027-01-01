<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;

/**
 * For the module that made the due (CreateModuleDue): its record was voided, rejected or deleted, so nothing is owed any
 * more. Only while nothing is settled (`409 due_has_payments`). Cancelling twice does nothing.
 */
final class CancelModuleDue
{
    public function __construct(private readonly DueBook $dues) {}

    /** @param  bool  $withoutActor  as in CreateModuleDue */
    public function handle(Due $due, bool $withoutActor = false): Due
    {
        return $this->dues->change($due->id, fn (Due $due) => $due->status = Due::CANCELLED, $withoutActor);
    }
}
