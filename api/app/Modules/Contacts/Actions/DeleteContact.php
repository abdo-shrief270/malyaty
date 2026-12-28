<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** Deletes a contact that nothing points at. One with dues or other records is archived instead. */
final class DeleteContact
{
    public function __construct(private readonly ContactUsage $usage, private readonly ActivityLogger $activity) {}

    public function handle(Contact $contact): void
    {
        DB::transaction(function () use ($contact): void {
            // Waits for rows that are being recorded on it right now, and keeps new ones out (EntryContacts).
            $contact = Contact::query()->lockForUpdate()->findOrFail($contact->id);
            if ($this->usage->isUsed($contact)) {
                throw ApiException::conflict('contact_in_use', __('contacts::errors.contact_in_use'));
            }

            $this->activity->record('contact.deleted', $contact, ['name' => $contact->name]);
            $contact->delete();
        });
    }
}
