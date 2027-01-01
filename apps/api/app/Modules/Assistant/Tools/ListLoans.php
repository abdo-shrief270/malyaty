<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListLoans extends ReadTool
{
    public function name(): string
    {
        return 'list_loans';
    }

    public function description(): string
    {
        return 'Money lent and borrowed, the newest first, with what is still owed of it. With `by_person` instead who owes what over everything, loans, shared costs, invoices and the rest: each contact with something open, the one with the most first. A contact can owe the user (`receivable`) and be owed (`payable`) at once: name both, never set them off against each other.';
    }

    protected function module(): string
    {
        return 'people_ledger';
    }

    protected function permissions(): array
    {
        return ['people_ledger.view'];
    }

    protected function fields(): array
    {
        return [
            'by_person' => self::flag('True for who owes what over everything. The filters are for loans only.'),
            'direction' => self::choice(['lent', 'borrowed']),
            'contact_id' => self::text('Only with this contact.'),
            'include_closed' => self::flag('Also those that are paid back or cancelled.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        if ($input->flag('by_person') === true) {
            return $api->get('people-balances', ['limit' => 30, ...$input->only('cursor')]);
        }

        return $api->get('loans', ['limit' => 30, ...$input->only('cursor'), 'filter' => [
            ...$input->only('direction', 'contact_id'),
            ...($input->flag('include_closed') === true ? [] : ['status' => 'open,partial']),
        ]]);
    }
}
