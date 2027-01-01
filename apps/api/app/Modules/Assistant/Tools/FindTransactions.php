<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class FindTransactions extends ReadTool
{
    public function name(): string
    {
        return 'find_transactions';
    }

    public function description(): string
    {
        return 'The transactions that fit all the filters, newest first, with totals of all of them: of the money that moved, so also what was lent, borrowed, paid back or paid for others, which is no spending or income. For sums over a period by category or month use `money_report`.';
    }

    protected function permissions(): array
    {
        return ['transactions.view'];
    }

    protected function fields(): array
    {
        return [
            'search' => self::text('Words of the description.'),
            'type' => self::choice(['expense', 'income', 'transfer']),
            'from' => self::day('The first day.'),
            'to' => self::day('The last day.'),
            'account_id' => self::text('In this account.'),
            'category_id' => self::text('In this category and those under it.'),
            'contact_id' => self::text('With this contact.'),
            'cost_center_id' => self::text('For this car or other thing, from `assets` in the context or `list_assets`, which has the sums.'),
            'status' => self::choice(['draft', 'pending', 'posted', 'void'], '"void" for cancelled ones. All but these when left out.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function fieldsOfModules(): array
    {
        return ['cost_center_id' => 'cost_centers'];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $filter = $input->only('search', 'type', 'status', 'account_id', 'category_id', 'contact_id', 'cost_center_id');
        $filter['occurred_on'] = array_filter(['from' => $input->text('from'), 'to' => $input->text('to')]);

        return $api->get('transactions', ['limit' => 20, 'filter' => $filter, ...$input->only('cursor')]);
    }
}
