<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;

/** What UpdateDue and ChangeModuleDue share: putting new values into a due that DueBook holds. */
final class DueChanges
{
    public function __construct(private readonly EntryContacts $contacts) {}

    /**
     * @param  array{contact_id?: string, direction?: string, title?: string, amount?: Money, due_on?: string|null, notes?: string|null, project_id?: string|null}  $data  only what changes
     */
    public function apply(Due $due, array $data): void
    {
        if (isset($data['contact_id']) && $data['contact_id'] !== $due->contact_id) {
            $data['contact_id'] = $this->contacts->one($data['contact_id'])->id;
        }
        if (isset($data['amount']) && $due->settled->isZero()) {
            // Both amounts are in the one currency of the row.
            $due->settled = Money::zero($data['amount']->currency);
        } elseif (isset($data['amount']) && $data['amount']->currency !== $due->currency) {
            throw DueBook::hasPayments();
        }

        $due->fill($data);
    }
}
