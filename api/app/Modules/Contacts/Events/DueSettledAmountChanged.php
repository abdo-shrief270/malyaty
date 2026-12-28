<?php

namespace App\Modules\Contacts\Events;

use App\Modules\Contacts\Models\Due;

/**
 * A payment was added to a due or taken back. For the module that made the due and keeps a status of its own: an
 * invoice is `partial`, `paid`, and after a payment was taken back neither. Read `$due->status` and `$due->settled`, and
 * find your record with `$due->origin_type` and `$due->origin_id`.
 *
 * Raised inside the transaction that changes the due, which holds its row. So the listener must not be queued: your
 * record and the due change together, and an exception undoes both.
 */
final readonly class DueSettledAmountChanged
{
    public function __construct(public Due $due) {}
}
