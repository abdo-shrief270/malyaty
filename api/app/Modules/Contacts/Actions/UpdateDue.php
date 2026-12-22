<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\DueChanges;
use App\Modules\Kernel\Money\Money;

/** A member changes, cancels or reopens a due that no other module made. */
final class UpdateDue
{
    public function __construct(private readonly DueBook $dues, private readonly DueChanges $changes) {}

    /**
     * @param  array{contact_id?: string, direction?: string, title?: string, amount?: Money, due_on?: string|null, notes?: string|null, is_cancelled?: bool}  $data  only what changes
     */
    public function handle(Due $due, array $data): Due
    {
        return $this->dues->change($due->id, function (Due $due) use ($data): void {
            DueBook::ensureHasNoOrigin($due);

            $isCancelled = $data['is_cancelled'] ?? null;
            unset($data['is_cancelled']);
            $this->changes->apply($due, $data);
            if ($isCancelled !== null && $isCancelled !== ($due->status === Due::CANCELLED)) {
                $due->status = $isCancelled ? Due::CANCELLED : Due::OPEN;
            }
        });
    }
}
