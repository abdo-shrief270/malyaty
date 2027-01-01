<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\MonthBudgets;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class DeleteRecord extends WriteTool
{
    private const array PATHS = ['account' => 'accounts', 'category' => 'categories', 'contact' => 'contacts', 'due' => 'dues', 'scheduled' => 'scheduled-items',
        'project' => 'projects', 'invoice' => 'invoices', 'time_entry' => 'time-entries',
        'budget' => 'budgets', 'goal' => 'goals'];

    public function name(): string
    {
        return 'delete_record';
    }

    public function description(): string
    {
        return 'Prepares deleting an account, a category, a contact, something owed, something that repeats, a project, an invoice that is still a draft or an entry of time, for good. Only for one made by mistake: what is in use cannot be deleted, and is put away with `is_archived` or `is_cancelled` instead, or a project with its `status`. Also takes away a limit of `list_budgets` or a goal. For a transaction use `remove_transaction`, for an issued invoice `cancel_invoice`.';
    }

    protected function permissions(): array
    {
        return ['accounts.delete', 'categories.delete', 'contacts.delete', 'dues.delete', 'scheduled.delete', 'projects.delete', 'invoicing.delete', 'time_tracking.delete',
            'budgets.delete', 'goals.delete'];
    }

    protected function fields(): array
    {
        return ['type' => self::choice(array_keys(self::PATHS)), 'id' => self::text('Its id.')];
    }

    protected function required(): array
    {
        return ['type', 'id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $type = $input->text('type') ?? '';
        $path = (self::PATHS[$type] ?? throw Refusal::input('`type` is not one of these.')).'/'.$input->id('id');
        $record = $api->get($path)['data'];
        $api->ask('DELETE', $path);

        $card = Card::of("delete_{$type}", 'trash-2')->danger($type === 'scheduled' ? 'recorded_stays' : 'gone')
            ->amount($record['amount'] ?? $record['total'] ?? $record['contract_amount'] ?? null, ($record['direction'] ?? null) === 'inflow' ? 1 : 0);
        if ($type === 'time_entry') {
            return $card->for($record['project']['name'])->row('project', $record['project']['name'])->row('time', $record['minutes'], 'duration')
                ->row('date', $record['worked_on'], 'date')->row('what', $record['note']);
        }
        if ($type === 'invoice') {
            return $card->for($record['contact']['name'])->row('contact', $record['contact']['name'])->row('invoice', $record['number'])->row('project', $record['project']['name'] ?? null)
                ->row('line', implode(' + ', array_column($record['items'], 'description')));
        }

        if ($type === 'budget') {
            $name = $record['category']['name'] ?? MonthBudgets::project($record, $api);

            return $card->note('limit_gone')->for($name)->row($record['category'] === null ? 'project' : 'category', $name)->row('begins_on', $record['period'] === 'total' ? $record['starts_on'] : null, 'date')
                ->row('ends_on', $record['ends_on'], 'date');
        }
        if ($type === 'goal') {
            return $card->note('goal_gone')->for($record['name'])->row('name', $record['name'])->row('target', $record['target'], 'money')->row('saved', $record['saved'], 'money');
        }

        $card->for($record['name'] ?? $record['title'])
            ->row(isset($record['title']) ? 'for' : 'name', $record['name'] ?? $record['title'])
            ->row('contact', in_array($type, ['due', 'project'], true) ? $record['contact']['name'] : null);
        // One that anything else is on cannot be deleted, so these are only planned.
        foreach ($record['milestones'] ?? [] as $stage) {
            $card->note('project_gone')->row('stage', $stage['title'])->row('price', $stage['amount'], 'money');
        }

        return $card;
    }
}
