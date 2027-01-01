<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListContacts extends ReadTool
{
    /** What Claude gets of each contact in a list. How to reach them, and the notes, only of the one it asks for. */
    private const array SHOWN = ['id', 'name', 'is_client', 'is_vendor', 'is_employee', 'is_person', 'is_archived', 'balance'];

    public function name(): string
    {
        return 'list_contacts';
    }

    public function description(): string
    {
        return 'Clients, vendors, employees and people, with what is open with each. With `contact_id`, one of them with phone, email and notes: only when the user asks for these.';
    }

    protected function permissions(): array
    {
        return ['contacts.view'];
    }

    protected function fields(): array
    {
        return [
            'contact_id' => self::text('Only this one, with phone, email and notes.'),
            'search' => self::text('A part of the name, phone or email. A name can be written in Arabic or in Latin letters: try the other when nothing is found.'),
            'role' => self::choice(['client', 'vendor', 'employee', 'person']),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('contact_id');
        if ($id !== null) {
            return $api->get("contacts/{$id}");
        }

        $answer = $api->get('contacts', ['limit' => 30, 'filter' => $input->only('search', 'role'), ...$input->only('cursor')]);
        $answer['data'] = array_map(fn (array $contact): array => array_intersect_key($contact, array_flip(self::SHOWN)), $answer['data']);

        return $answer;
    }
}
