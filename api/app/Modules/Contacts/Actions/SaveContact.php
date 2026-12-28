<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Support\Invalid;
use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Contacts\Support\SearchText;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds a contact of the acting member, or changes one, its archive included. Names may repeat: two people can have the
 * same one.
 */
final class SaveContact
{
    /** The log names these when they change and does not say what they were or are (see Models\Contact). */
    private const array UNLOGGED = ['phone', 'email', 'notes', 'linked_user_id'];

    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{name?: string, phone?: string|null, email?: string|null, notes?: string|null, is_client?: bool, is_vendor?: bool, is_employee?: bool, is_person?: bool, linked_user_id?: string|null, is_archived?: bool}  $data  a new one needs `name` and a role, a change only what changes
     */
    public function handle(?Contact $contact, array $data): Contact
    {
        if (isset($data['name'])) {
            $data['name'] = Str::squish($data['name']);
        }
        if (isset($data['phone'])) {
            $data['phone'] = SearchText::phone($data['phone']);
        }

        try {
            return DB::transaction(fn (): Contact => $this->save($contact, $data));
        } catch (UniqueConstraintViolationException) {
            // The index decides, so two requests at once cannot link one member twice.
            throw Invalid::field('linked_user_id', 'linked_user_taken');
        }
    }

    /**
     * @param  array{name?: string, phone?: string|null, email?: string|null, notes?: string|null, is_client?: bool, is_vendor?: bool, is_employee?: bool, is_person?: bool, linked_user_id?: string|null, is_archived?: bool}  $data
     */
    private function save(?Contact $contact, array $data): Contact
    {
        // Not `for update`: a change need not wait for the dues that are being written at this moment (EntryContacts).
        $contact = $contact === null
            ? new Contact(['created_by' => $this->context->userId()])
            : Contact::query()->lock('for no key update')->findOrFail($contact->id);
        $contact->fill($data);

        if (SearchText::key((string) $contact->name) === '') {
            throw Invalid::field('name', 'name_not_visible');
        }
        if (! $contact->hasRole()) {
            throw Invalid::field('is_client', 'role_missing');
        }
        if ($contact->linked_user_id !== null && $contact->isDirty('linked_user_id')) {
            $isMember = WorkspaceMember::query()->where('user_id', $contact->linked_user_id)->where('status', WorkspaceMember::ACTIVE)->exists();
            if (! $isMember) {
                // The same for "no such user" and "not in this workspace".
                throw Invalid::field('linked_user_id', 'linked_user_unknown');
            }
        }
        if (! $contact->isDirty()) {
            return $contact;
        }

        $created = ! $contact->exists;
        if ($created) {
            $changes = ['name' => $contact->name, ...array_filter($contact->only(['is_client', 'is_vendor', 'is_employee', 'is_person']))];
        } else {
            $changes = ActivityLogger::changes($contact);
            $unlogged = array_values(array_filter(self::UNLOGGED, fn (string $field) => $contact->isDirty($field)));
            if ($unlogged !== []) {
                $changes['also_changed'] = $unlogged;
            }
        }
        PrivateQuery::run(fn () => $contact->save());
        $this->activity->record($created ? 'contact.created' : 'contact.updated', $contact, $changes);

        return $contact;
    }
}
