<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\DueChanges;
use App\Modules\Kernel\Money\Money;

/**
 * For the module that made the due (CreateModuleDue): its record changed. The rules are those of the endpoint: once
 * something is settled the contact, direction and currency are fixed (`409 due_has_payments`), and the amount cannot go
 * below what is settled (`422 validation_failed` on `amount`).
 */
final class ChangeModuleDue
{
    public function __construct(private readonly DueBook $dues, private readonly DueChanges $changes) {}

    /**
     * @param  array{contact_id?: string, title?: string, amount?: Money, due_on?: string|null, notes?: string|null, project_id?: string|null}  $data  only what changes
     * @param  bool  $withoutActor  as in CreateModuleDue
     */
    public function handle(Due $due, array $data, bool $withoutActor = false): Due
    {
        return $this->dues->change($due->id, fn (Due $due) => $this->changes->apply($due, $data), $withoutActor);
    }
}
