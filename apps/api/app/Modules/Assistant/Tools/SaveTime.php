<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveTime extends WriteTool
{
    public function name(): string
    {
        return 'save_time';
    }

    public function description(): string
    {
        return 'Prepares time the user worked on a project, one call for each day and project, or a change of an entry when `time_entry_id` is passed. Time on an invoice stays as it is. To remove an entry use `delete_record`.';
    }

    protected function module(): string
    {
        return 'time_tracking';
    }

    protected function permissions(): array
    {
        return ['time_tracking.create', 'time_tracking.update'];
    }

    protected function fields(): array
    {
        return [
            'time_entry_id' => self::text('The one to change, from `list_time`. Leave it out for new time.'),
            'project_id' => self::text('From `list_projects`. New time needs it.'),
            'minutes' => ['type' => 'integer', 'description' => 'How long, in minutes: three and a half hours are 210. New time needs it.'],
            'date' => self::day('The day it was worked, today or before. Today when left out of new time.'),
            'note' => self::text('What was done, in a few of the user\'s own words. Empty to remove it.'),
            'is_billable' => self::flag('False when the client does not pay for it. True when left out of new time.'),
        ];
    }

    public function settle(array $input, string $today): array
    {
        $fields = new ToolInput($input);

        // An entry that is there keeps its day.
        return $fields->has('time_entry_id') || $fields->has('date') ? $input : [...$input, 'date' => $today];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('time_entry_id');
        $before = $id === null ? null : $api->get("time-entries/{$id}")['data'];
        $fields = $input->only('project_id', 'note', 'minutes');
        if ($input->has('date')) {
            $fields['worked_on'] = $input->text('date');
        }
        if ($input->flag('is_billable') !== null) {
            $fields['billable'] = $input->flag('is_billable');
        }
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'time-entries' : "time-entries/{$id}", $fields)['data'];

        $yesNo = fn (?array $entry): ?string => $entry === null ? null : ($entry['billable'] ? 'yes' : 'no');
        $card = Card::of($id === null ? 'new_time' : 'change_time', $id === null ? 'clock' : 'pencil')->for($after['project']['name'])->links('time_entry', $after['id'])
            ->change('project', $before['project']['name'] ?? null, $after['project']['name'])
            ->change('time', $before['minutes'] ?? null, $after['minutes'], 'duration')
            ->change('date', $before['worked_on'] ?? null, $after['worked_on'], 'date')
            ->change('what', $before['note'] ?? null, $after['note'])
            ->change('billable', $yesNo($before), $yesNo($after), 'choice');

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
