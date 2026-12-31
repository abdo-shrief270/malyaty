<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class DeleteRecord extends WriteTool
{
    private const array PATHS = ['account' => 'accounts', 'category' => 'categories', 'contact' => 'contacts', 'due' => 'dues', 'scheduled' => 'scheduled-items'];

    public function name(): string
    {
        return 'delete_record';
    }

    public function description(): string
    {
        return 'Prepares deleting an account, a category, a contact, something owed or something that repeats, for good. Only for one made by mistake: what is in use cannot be deleted, and is put away with `is_archived` or `is_cancelled` instead. For a transaction use `remove_transaction`.';
    }

    protected function permissions(): array
    {
        return ['accounts.delete', 'categories.delete', 'contacts.delete', 'dues.delete', 'scheduled.delete'];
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

        return Card::of("delete_{$type}", 'trash-2')->for($record['name'] ?? $record['title'])->danger($type === 'scheduled' ? 'recorded_stays' : 'gone')
            ->amount($record['amount'] ?? null, ($record['direction'] ?? null) === 'inflow' ? 1 : 0)
            ->row(isset($record['title']) ? 'for' : 'name', $record['name'] ?? $record['title'])
            ->row('contact', $type === 'due' ? $record['contact']['name'] : null);
    }
}
