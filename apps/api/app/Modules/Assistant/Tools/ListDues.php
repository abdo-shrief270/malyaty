<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListDues extends ReadTool
{
    public function name(): string
    {
        return 'list_dues';
    }

    public function description(): string
    {
        return 'Money that is owed to the user (`receivable`) and by the user (`payable`), the next to be paid first. Look here before recording money that came from somebody or went to them: it may pay one of these. `kind` says what it is for: what is paid of a `loan` or a `shared_expense` is neither income nor spending.';
    }

    protected function permissions(): array
    {
        return ['dues.view'];
    }

    protected function fields(): array
    {
        return [
            'direction' => self::choice(['receivable', 'payable']),
            'contact_id' => self::text('Only with this contact.'),
            'kind' => self::choice(['loan', 'shared_expense', 'invoice', 'milestone', 'other']),
            'include_closed' => self::flag('Also those that are paid or cancelled.'),
            'only_overdue' => self::flag('Only those whose day has passed.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return $api->get('dues', ['limit' => 30, 'sort' => 'due_on', ...$input->only('cursor'), 'filter' => [
            ...$input->only('direction', 'contact_id', 'kind'),
            ...($input->flag('include_closed') === true ? [] : ['status' => 'open,partial']),
            ...($input->flag('only_overdue') === true ? ['overdue' => '1'] : []),
        ]]);
    }
}
