<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The contacts a client chose for a row of this or another module. Call it inside the transaction that writes the row:
 *
 *     DB::transaction(function () use ($data) {
 *         $contact = $this->contacts->one($data['contact_id']);
 *         Project::query()->create(['contact_id' => $contact->id, ...]);
 *     });
 *
 * Until that transaction ends the contact cannot be deleted: Actions\DeleteContact needs the row `for update`, which
 * `for key share` keeps waiting. The other way around, this waits for a delete that is under way and then finds nothing.
 * Other changes do not wait, so a row can still land on a contact that is being archived at that moment.
 *
 * It says nothing about roles: a module that needs a vendor looks at `is_vendor` of what it gets.
 */
final class EntryContacts
{
    /**
     * @param  string  $field  where a `422 validation_failed` points
     * @param  string|null  $current  the contact the row has already: it may stay although it is archived
     */
    public function one(string $id, string $field = 'contact_id', ?string $current = null): Contact
    {
        return $this->many([$field => $id], $current === null ? [] : [$current])[$field];
    }

    /**
     * Several at once, in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  contact ids by the field they came in, such as `shares.0.contact_id`
     * @param  array<string>  $current  the contacts the row has already
     * @return array<string, Contact> by the same fields
     */
    public function many(array $ids, array $current = []): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Contacts are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = Contact::query()->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))
            ->lock('for key share')->get()->keyBy('id');

        $contacts = $problems = [];
        foreach ($ids as $field => $id) {
            $contact = $found->get($id);
            $problem = match (true) {
                // The same for "not there" and "not yours".
                $contact === null => 'contact_unknown',
                $contact->is_archived && ! in_array($id, $current, true) => 'contact_is_archived',
                default => null,
            };
            if ($problem !== null) {
                $problems[$field] = [__('contacts::errors.'.$problem)];
            } else {
                $contacts[$field] = $contact;
            }
        }

        return $problems === [] ? $contacts : throw ApiException::unprocessable('validation_failed', details: ['fields' => $problems]);
    }
}
