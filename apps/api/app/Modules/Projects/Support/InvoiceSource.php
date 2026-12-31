<?php

namespace App\Modules\Projects\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * What invoicing tells the modules it does not know: which work is on an invoice that is not cancelled, drafts included. It
 * registers its own in BillableWork.
 *
 * @phpstan-type WorkInvoice array{id: string, number: string|null, status: string, due_on: string|null}
 */
interface InvoiceSource
{
    /**
     * @param  list<string>  $ids
     * @return array<string, WorkInvoice> by milestone
     */
    public function ofMilestones(array $ids): array;

    /**
     * @param  list<string>  $ids
     * @return array<string, WorkInvoice> by time entry
     */
    public function ofTime(array $ids): array;

    /** The ids of all time entries of the workspace that are on one, as a subquery for `whereIn`. */
    public function timeEntryIds(): Builder;
}
