<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

/** The mail is queued after the commit, and its count comes back with a rollback, so trying it sends nothing and costs nothing. */
final class SendInvoice extends WriteTool
{
    public function name(): string
    {
        return 'send_invoice';
    }

    public function description(): string
    {
        return 'Prepares emailing an invoice to the client, as a PDF. A draft is issued by it. It can be sent again.';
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
        return [
            'invoice_id' => self::text('From `list_invoices`.'),
            'to' => self::text('Another email address than that of the client, only when the user says it.'),
            'message' => self::text('What the email says, in the language of the invoice, only when the user wants something certain in it. A usual greeting when left out.'),
        ];
    }

    protected function required(): array
    {
        return ['invoice_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'invoices/'.$input->id('invoice_id');
        $isDraft = $api->get($path)['data']['status'] === 'draft';
        $message = $input->text('message');
        $after = $api->ask('POST', $path.'/send', array_filter(['to' => $input->text('to'), 'message' => $message]))['data'];

        $card = Card::of('send_invoice', 'file-text')->for($after['number'])->amount($after['total'])->links('invoice', $after['id'])
            ->note($isDraft ? 'invoice_issued_emailed' : 'invoice_emailed')
            ->row('sent_to', $after['last_sent_to'])
            ->row('message', $message);
        if ($isDraft) {
            // Nothing of it can be changed after this, so all of it is shown.
            return InvoiceCards::whole($card, $after, $api);
        }

        return $card->row('invoice', $after['number'])
            ->row('contact', $after['contact']['name'])
            ->row('project', $after['project']['name'] ?? null)
            ->row('date', $after['issued_on'], 'date')
            ->row('due_on', $after['due_on'], 'date');
    }
}
