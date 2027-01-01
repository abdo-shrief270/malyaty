<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class CancelInvoice extends WriteTool
{
    public function name(): string
    {
        return 'cancel_invoice';
    }

    public function description(): string
    {
        return 'Prepares cancelling an issued invoice that nothing is paid of, for good. It keeps its number, and what was on it can go on another one. A draft is deleted with `delete_record` instead.';
    }

    protected function module(): string
    {
        return 'invoicing';
    }

    protected function permissions(): array
    {
        return ['invoicing.update'];
    }

    protected function fields(): array
    {
        return ['invoice_id' => self::text('From `list_invoices`.')];
    }

    protected function required(): array
    {
        return ['invoice_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $invoice = $api->ask('POST', 'invoices/'.$input->id('invoice_id').'/void')['data'];

        $card = Card::of('cancel_invoice', 'x')->for($invoice['number'])->amount($invoice['total'])->danger('invoice_cancelled')
            ->row('invoice', $invoice['number'])
            ->row('contact', $invoice['contact']['name'])
            ->row('project', $invoice['project']['name'] ?? null)
            ->row('date', $invoice['issued_on'], 'date');
        $stages = array_filter(array_column($invoice['items'], 'milestone_id'));
        if ($stages !== []) {
            // What the client owed for a stage before it came on the invoice, they owe again. The others are only planned again.
            foreach ($api->get("projects/{$invoice['project']['id']}")['data']['milestones'] as $stage) {
                if ($stage['status'] === 'due' && in_array($stage['id'], $stages, true)) {
                    $card->row('stage', $stage['title'])->row('owed_again', $stage['amount'], 'money');
                }
            }
        }

        return $card;
    }
}
