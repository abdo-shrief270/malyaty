<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveDue extends WriteTool
{
    public function name(): string
    {
        return 'save_due';
    }

    public function description(): string
    {
        return 'Prepares money somebody owes the user (`receivable`) or the user owes somebody (`payable`), or a change of one when `due_id` is passed. No money moves. When it is paid use `settle_due`. Money the user lent or borrowed is `save_loan`, and only a change of it comes here. The part of a `shared_expense` is changed with `split_expense`.';
    }

    protected function permissions(): array
    {
        return ['dues.create', 'dues.update'];
    }

    protected function fields(): array
    {
        return [
            'due_id' => self::text('The one to change, from `list_dues`. Leave it out for a new one.'),
            'contact_id' => self::text('Who, from `list_contacts`. Prepare a new contact first when they are not there, and wait until it is saved.'),
            'direction' => self::choice(['receivable', 'payable']),
            'title' => self::text('What it is for, in a few words.'),
            'amount' => self::amount('The whole amount.'),
            'currency' => self::text('ISO 4217 code. The base currency when left out.'),
            'due_on' => self::day('When it should be paid, when the user says it.'),
            'notes' => self::text('Empty to remove them.'),
            'is_cancelled' => self::flag('True when it will not be paid any more. Only for one that is there. A loan that was recorded by mistake is taken back with `delete_record`.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('due_id');
        $before = $id === null ? null : $api->get("dues/{$id}")['data'];
        $fields = $input->only('contact_id', 'direction', 'title', 'due_on', 'notes', ...($id === null ? [] : ['is_cancelled']));
        if ($input->has('amount')) {
            $currency = $input->text('currency') ?? $before['amount']['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency'];
            $fields['amount'] = $input->money('amount', $currency);
        }
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'dues' : "dues/{$id}", $fields)['data'];

        $title = $after['direction'] === 'receivable' ? 'receivable' : 'payable';
        $card = Card::of($id === null ? $title : "change_{$title}", $id === null ? 'hand-coins' : 'pencil')->for($after['title'])->amount($after['amount'])->links('due', $after['id']);
        if ($before === null) {
            return $card->row('contact', $after['contact']['name'])->row('for', $after['title'])->row('due_on', $after['due_on'], 'date')->row('notes', $after['notes']);
        }
        $card->change('amount', $before['amount'], $after['amount'], 'money')
            ->change('contact', $before['contact']['name'], $after['contact']['name'])
            ->change('direction', $before['direction'], $after['direction'], 'choice')
            ->change('for', $before['title'], $after['title'])
            ->change('due_on', $before['due_on'], $after['due_on'], 'date')
            ->change('notes', $before['notes'], $after['notes'])
            ->change('cancelled', $before['status'] === 'cancelled' ? 'yes' : 'no', $after['status'] === 'cancelled' ? 'yes' : 'no', 'choice');

        if ($after['kind'] === 'loan' && ($before['amount'] !== $after['amount'] || $before['status'] !== $after['status'])) {
            // Its transaction is another record, which the member may not even see.
            $card->note('loan_money_stays');
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
