<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Contact;
use Closure;

/**
 * Who uses a contact. A contact in use cannot be deleted, and this module does not know the tables of the others, so a
 * module that stores a `contact_id` registers a check in its service provider:
 *
 *     $this->app->make(ContactUsage::class)->register('transactions',
 *         fn (string $contactId): bool => Transaction::query()->where('contact_id', $contactId)->exists());
 *
 * It must: a contact is soft-deleted, so a foreign key alone stops nothing. The check runs with the workspace bound,
 * inside the transaction that holds the contact's row, and counts every row, also the private ones and the deleted ones
 * that could come back: the answer to the client says only that the contact is in use.
 */
final class ContactUsage
{
    /** @var array<string, Closure(string): bool> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(string): bool  $isUsed  gets the contact's id
     */
    public function register(string $module, Closure $isUsed): void
    {
        $this->checks[$module] = $isUsed;
    }

    public function isUsed(Contact $contact): bool
    {
        // Settled and cancelled dues are its history. Deleted ones never come back.
        if ($contact->dues()->exists()) {
            return true;
        }
        foreach ($this->checks as $isUsed) {
            if ($isUsed($contact->id)) {
                return true;
            }
        }

        return false;
    }
}
