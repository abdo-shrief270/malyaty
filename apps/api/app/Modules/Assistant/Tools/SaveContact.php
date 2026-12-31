<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveContact extends WriteTool
{
    private const array ROLES = ['is_client' => 'client', 'is_vendor' => 'vendor', 'is_employee' => 'employee', 'is_person' => 'person'];

    public function name(): string
    {
        return 'save_contact';
    }

    public function description(): string
    {
        return 'Prepares a new contact, or a change of one when `contact_id` is passed. Look with `list_contacts` first whether they are there already.';
    }

    protected function permissions(): array
    {
        return ['contacts.create', 'contacts.update'];
    }

    protected function fields(): array
    {
        return [
            'contact_id' => self::text('The one to change. Leave it out for a new one.'),
            'name' => self::text('Their name.'),
            'phone' => self::text('Empty to remove it.'),
            'email' => self::text('Empty to remove it.'),
            'notes' => self::text('Empty to remove them.'),
            'is_client' => self::flag('They pay the user for work.'),
            'is_vendor' => self::flag('The user buys from them.'),
            'is_employee' => self::flag('They work for the user.'),
            'is_person' => self::flag('A friend or a relative. A new contact needs at least one of these four.'),
            'is_archived' => self::flag('True to put them away, false to bring them back. Only for one that is there.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('contact_id');
        $before = $id === null ? null : $api->get("contacts/{$id}")['data'];
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'contacts' : "contacts/{$id}", $input->only('name', 'phone', 'email', 'notes', ...array_keys(self::ROLES), ...($id === null ? [] : ['is_archived'])))['data'];
        $roles = fn (?array $contact): array => $contact === null ? [] : array_values(array_filter(self::ROLES, fn (string $flag) => $contact[$flag], ARRAY_FILTER_USE_KEY));

        $card = Card::of($id === null ? 'new_contact' : 'change_contact', $id === null ? 'user-plus' : 'pencil')->for($after['name'])->links('contact', $after['id'])
            ->change('name', $before['name'] ?? null, $after['name'])
            ->change('roles', $roles($before), $roles($after), 'choices');
        foreach (['phone', 'email', 'notes'] as $field) {
            $card->change($field, $before[$field] ?? null, $after[$field]);
        }
        $card->change('archived', ($before['is_archived'] ?? false) ? 'yes' : 'no', $after['is_archived'] ? 'yes' : 'no', 'choice');

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
