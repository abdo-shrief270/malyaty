<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Attachments\Actions\DeleteRecordAttachments;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use Illuminate\Support\Facades\DB;

/** Deletes a due that was noted by mistake, with its files: nothing is settled, and no other module made it. */
final class DeleteDue
{
    public function __construct(private readonly DueBook $dues, private readonly DeleteRecordAttachments $deleteAttachments) {}

    public function handle(Due $due): void
    {
        DueBook::ensureHasNoOrigin($due);
        DB::transaction(function () use ($due): void {
            $this->dues->takeTurn();
            // A deleted due never comes back. First, because it takes the stronger lock on the due.
            $this->deleteAttachments->handle($due);
            $this->dues->remove($due->id);
        });
    }
}
