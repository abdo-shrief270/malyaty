<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListContacts extends ReadTool
{
    public function name(): string
    {
        return 'list_contacts';
    }

    public function description(): string
    {
        return 'Clients, vendors, employees and people, with what is open with each.';
    }

    protected function permissions(): array
    {
        return ['contacts.view'];
    }

    protected function fields(): array
    {
        return [
            'search' => self::text('A part of the name, phone or email. A name can be written in Arabic or in Latin letters: try the other when nothing is found.'),
            'role' => self::choice(['client', 'vendor', 'employee', 'person']),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return $api->get('contacts', ['limit' => 30, 'filter' => $input->only('search', 'role'), ...$input->only('cursor')]);
    }
}
