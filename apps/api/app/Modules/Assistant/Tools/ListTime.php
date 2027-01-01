<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListTime extends ReadTool
{
    public function name(): string
    {
        return 'list_time';
    }

    public function description(): string
    {
        return 'Time worked on projects, the newest first, with totals of all that fits the filters: how much, and what of it is on no invoice yet and what that is worth. Time comes in minutes: tell it in hours and minutes.';
    }

    protected function module(): string
    {
        return 'time_tracking';
    }

    protected function permissions(): array
    {
        return ['time_tracking.view'];
    }

    protected function fields(): array
    {
        return [
            'project_id' => self::text('Only on this project.'),
            'only_mine' => self::flag('Only what the user worked, without the other members.'),
            'from' => self::day('The first day.'),
            'to' => self::day('The last day.'),
            'is_invoiced' => self::flag('False for time that is on no invoice yet, true for the rest.'),
            'is_billable' => self::flag('Whether the client pays for it.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $flags = array_filter(['invoiced' => $input->flag('is_invoiced'), 'billable' => $input->flag('is_billable')], is_bool(...));

        return $api->get('time-entries', ['limit' => 30, ...$input->only('cursor'), 'filter' => [
            ...$input->only('project_id'),
            ...($input->flag('only_mine') === true ? ['user_id' => $api->get('me')['data']['id']] : []),
            ...$flags,
            'worked_on' => array_filter(['from' => $input->text('from'), 'to' => $input->text('to')]),
        ]]);
    }
}
