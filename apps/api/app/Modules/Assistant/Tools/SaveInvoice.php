<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/**
 * Drafts, and issuing them. Not emailing: that counts the mail towards a limit, outside the database, and a rollback does not
 * give it back, so every card would cost one of the ten an hour.
 */
final class SaveInvoice extends WriteTool
{
    /** As many entries of time as one invoice takes. */
    private const int MAX_TIME = 1000;

    public function name(): string
    {
        return 'save_invoice';
    }

    public function description(): string
    {
        return 'Prepares an invoice to a client, or a change of a draft when `invoice_id` is passed. It stays a draft, which asks for nothing, unless `issue` is true. A new one needs `lines` and either a project or a client. It cannot email an invoice: the user does that on its page.';
    }

    protected function module(): string
    {
        return 'invoicing';
    }

    protected function permissions(): array
    {
        return ['invoicing.create', 'invoicing.update'];
    }

    protected function fields(): array
    {
        return [
            'invoice_id' => self::text('The draft to change or to issue, from `list_invoices`. Leave it out for a new one.'),
            'project_id' => self::text('The project it is for, from `list_projects`. It gives the client and the currency.'),
            'contact_id' => self::text('The client, from `list_contacts`. Only without a project.'),
            'currency' => self::text('ISO 4217 code. Only without a project. The base currency when left out.'),
            'lines' => ['type' => 'array', 'maxItems' => 100, 'description' => 'What it asks money for. For a draft that is there these take the place of all its lines, so name the ones that stay with `keeps_line`.', 'items' => ['type' => 'object', 'properties' => [
                'keeps_line' => ['type' => 'integer', 'description' => 'The number of a line of this draft that stays, from `list_invoices`. The other fields change something of it.'],
                'description' => self::text('What the client reads. Every new line needs it.'),
                'quantity' => self::text('Such as "2" or "1.5". One when left out.'),
                'price' => self::amount('For one. Leave it out for a stage, and for time at the price of the project.'),
                'stage_id' => self::text('A stage of the project that this line is for.'),
                'unbilled_time' => self::flag('True for the time on the project that is on no invoice yet. It gives the quantity.'),
                'worked_from' => self::day('Only time from this day on.'),
                'worked_to' => self::day('Only time until this day.'),
            ]]],
            'discount' => self::amount('Off the whole invoice. "0" to remove it.'),
            'issued_on' => self::day('The date on it. The day it is issued when left out.'),
            'due_on' => self::day('When it should be paid, when the user says it.'),
            'language' => self::choice(['ar', 'en'], 'Of the invoice, when the user says it.'),
            'number' => self::text('Only when the user wants a certain one. Issuing it gives it the next.'),
            'notes' => self::text('For the client to read. Empty to remove them.'),
            'issue' => self::flag('True to issue it, when the user says so: it gets its number, the client owes it from then on, and it can only be cancelled after that, not changed.'),
        ];
    }

    public function settle(array $input, string $today): array
    {
        $fields = new ToolInput($input);
        $isIssuedNow = $fields->flag('issue') === true && ! $fields->has('invoice_id') && ! $fields->has('issued_on');

        return $isIssuedNow ? [...$input, 'issued_on' => $today] : $input;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('invoice_id');
        $before = $id === null ? null : $api->get("invoices/{$id}")['data'];
        $fields = $this->fieldsOf($input, $before, $api);
        $after = $before !== null && $fields === [] ? $before : $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'invoices' : "invoices/{$id}", $fields)['data'];

        if ($input->flag('issue') === true) {
            $after = $api->ask('POST', "invoices/{$after['id']}/issue")['data'];

            // Nothing of it can be changed after this, so all of it is shown.
            return InvoiceCards::whole(self::card('issue_invoice', 'file-text', $after)->note('invoice_issued'), $after, $api);
        }
        if ($before === null) {
            return InvoiceCards::whole(self::card('new_invoice', 'file-text', $after)->note('invoice_draft'), $after, $api);
        }

        $card = self::card('change_invoice', 'pencil', $after)
            ->change('invoice', $before['number'], $after['number'])
            ->change('contact', $before['contact']['name'], $after['contact']['name'])
            ->change('project', $before['project']['name'] ?? null, $after['project']['name'] ?? null)
            ->change('total', $before['total'], $after['total'], 'money');
        if (InvoiceCards::comparable($before) !== InvoiceCards::comparable($after)) {
            InvoiceCards::lines($card, $after, $api);
        }
        $card->change('discount', $before['discount'], $after['discount'], 'money')
            ->change('date', $before['issued_on'], $after['issued_on'], 'date')
            ->change('due_on', $before['due_on'], $after['due_on'], 'date')
            ->change('language', $before['language'], $after['language'], 'choice')
            ->change('notes', $before['notes'], $after['notes']);

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }

    /** @param  array<string, mixed>  $invoice */
    private static function card(string $title, string $icon, array $invoice): Card
    {
        return Card::of($title, $icon)->for($invoice['number'] ?? $invoice['contact']['name'])->amount($invoice['total'])->links('invoice', $invoice['id']);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>
     */
    private function fieldsOf(ToolInput $input, ?array $before, InnerApi $api): array
    {
        $fields = $input->only('project_id', 'contact_id', 'currency', 'issued_on', 'due_on', 'language', 'number', 'notes');
        $hasLines = is_array($input->values['lines'] ?? null) && $input->values['lines'] !== [];
        if (! $hasLines && ! $input->has('discount')) {
            return $fields;
        }

        $projectId = array_key_exists('project_id', $fields) ? $input->optionalId('project_id') : ($before['project']['id'] ?? null);
        $currency = match (true) {
            $input->has('project_id') => $api->get("projects/{$projectId}")['data']['currency'],
            $input->has('currency') => (string) $input->text('currency'),
            default => $before['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency'],
        };
        if ($input->has('discount')) {
            $fields['discount'] = $input->money('discount', $currency);
        }
        if ($hasLines) {
            $fields['items'] = $this->lines(array_values($input->values['lines']), $before['items'] ?? [], $projectId, $currency, $api);
        }

        return $fields;
    }

    /**
     * @param  list<mixed>  $wanted
     * @param  list<array<string, mixed>>  $old  the lines of the draft
     * @return list<array<string, mixed>>
     */
    private function lines(array $wanted, array $old, ?string $projectId, string $currency, InnerApi $api): array
    {
        $wanted = array_map(fn (mixed $values) => new ToolInput(is_array($values) ? $values : []), $wanted);
        $kept = array_map(function (ToolInput $line) use ($old): ?array {
            $number = $line->text('keeps_line');

            return $number === null ? null : ($old[(int) $number - 1] ?? throw Refusal::input('`keeps_line` is not the number of a line of this draft. See `list_invoices` with `invoice_id`.'));
        }, $wanted);
        // The time of a line that goes is free for the others.
        $free = array_diff(self::timeOn($old), self::timeOn(array_filter($kept)));

        $lines = [];
        foreach ($wanted as $index => $line) {
            $item = array_intersect_key($kept[$index] ?? [], array_flip(['description', 'quantity', 'unit_amount', 'milestone_id', 'time_entry_ids']));
            foreach (['description', 'quantity'] as $field) {
                if ($line->has($field)) {
                    $item[$field] = $line->text($field);
                }
            }
            if ($line->has('price')) {
                $item['unit_amount'] = $line->money('price', $currency);
            }
            if ($line->has('stage_id')) {
                $item['milestone_id'] = $line->id('stage_id');
            }
            if ($line->flag('unbilled_time') === true) {
                $projectId ?? throw Refusal::input('`unbilled_time` needs a project.');
                $item['time_entry_ids'] = $this->time($line, self::timeOn([$item]), $free, $projectId, $api);
            }
            $lines[] = $item;
        }

        return $lines;
    }

    /**
     * @param  list<string>  $ids  what is on the line already
     * @param  array<string>  $free  time on this draft that can go on any line
     * @return list<string>
     */
    private function time(ToolInput $line, array $ids, array $free, string $projectId, InnerApi $api): array
    {
        $days = array_filter(['from' => $line->text('worked_from'), 'to' => $line->text('worked_to')]);
        if ($free !== [] && $days !== []) {
            $free = array_intersect($free, $this->entries($projectId, $days, isInvoiced: true, api: $api));
        }
        $ids = array_values(array_unique([...$ids, ...$free, ...$this->entries($projectId, $days, isInvoiced: false, api: $api)]));

        return match (true) {
            $ids === [] => throw Refusal::input('There is no time on this project in those days that the client pays for and that is on no invoice.'),
            count($ids) > self::MAX_TIME => throw Refusal::input('That is more time than fits on one invoice. Take fewer days with `worked_from` and `worked_to`.'),
            default => $ids,
        };
    }

    /**
     * @param  array<string, string>  $days
     * @return list<string>
     */
    private function entries(string $projectId, array $days, bool $isInvoiced, InnerApi $api): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $api->get('time-entries', ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor]),
                'filter' => ['project_id' => $projectId, 'billable' => true, 'invoiced' => $isInvoiced, 'worked_on' => $days]]);
            $ids = [...$ids, ...array_column($page['data'], 'id')];
            $cursor = $page['meta']['next_cursor'];
            // One page more than fits says that it is too much. Of what is invoiced it could be years.
        } while ($cursor !== null && ($isInvoiced || count($ids) <= self::MAX_TIME));

        return $ids;
    }

    /**
     * @param  array<array<string, mixed>>  $lines
     * @return list<string>
     */
    private static function timeOn(array $lines): array
    {
        $ids = [];
        foreach ($lines as $line) {
            foreach ($line['time_entry_ids'] ?? [] as $id) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
