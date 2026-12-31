<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListScheduled extends ReadTool
{
    public function name(): string
    {
        return 'list_scheduled';
    }

    public function description(): string
    {
        return 'What repeats, such as a salary, the rent or a subscription. With `days`, the single days of it that are open or passed: what is coming, what is late, what still has to be confirmed. Look here before recording a salary, rent or a bill: a day of it may be waiting for exactly that.';
    }

    protected function module(): string
    {
        return 'scheduled';
    }

    protected function permissions(): array
    {
        return ['scheduled.view'];
    }

    protected function fields(): array
    {
        return [
            'days' => self::flag('True for the days, false for what repeats.'),
            'direction' => self::choice(['inflow', 'outflow']),
            'scheduled_id' => self::text('Only the days of this one.'),
            'from' => self::day('Only days from this one on.'),
            'to' => self::day('Only days until this one. Without it, a month ahead.'),
            'include_closed' => self::flag('Also days that are recorded or skipped.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $page = ['limit' => 40, ...$input->only('cursor')];
        if ($input->flag('days') !== true && ! $input->has('scheduled_id')) {
            return $api->get('scheduled-items', [...$page, 'filter' => $input->only('direction')]);
        }

        return $api->get('scheduled-occurrences', [...$page, 'filter' => [
            ...$input->only('direction'),
            ...($input->has('scheduled_id') ? ['scheduled_item_id' => $input->id('scheduled_id')] : []),
            ...($input->flag('include_closed') === true ? [] : ['status' => 'open']),
            'due_on' => array_filter(['from' => $input->text('from'), 'to' => $input->text('to') ?? now()->addMonth()->toDateString()]),
        ]]);
    }
}
