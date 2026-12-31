<?php

namespace App\Modules\Projects\Support;

/** What time tracking tells the modules it does not know. It registers its own in BillableWork. */
interface TimeSource
{
    /**
     * The time worked on projects, everybody's.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{worked: int, billable: int}> minutes, by project; one without time may be left out
     */
    public function minutes(array $projectIds): array;

    /**
     * Entries that go on an invoice, held `for share` until the transaction ends: nobody changes or deletes them meanwhile.
     *
     * @param  list<string>  $ids
     * @return array<string, array{project_id: string, minutes: int, is_billable: bool}> by id, without those that are not there
     */
    public function hold(array $ids): array;
}
