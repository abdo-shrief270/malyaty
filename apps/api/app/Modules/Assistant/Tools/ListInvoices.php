<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListInvoices extends ReadTool
{
    /** What Claude gets of one invoice. Not who it is from and to, with their address, bank and email: no answer needs that. */
    private const array SHOWN = [
        'id', 'number', 'status', 'is_overdue', 'contact', 'project', 'currency', 'subtotal', 'discount', 'total', 'paid', 'waiting', 'remaining',
        'issued_on', 'due_on', 'language', 'last_sent_at', 'notes', 'items', 'payments',
    ];

    public function name(): string
    {
        return 'list_invoices';
    }

    public function description(): string
    {
        return 'Invoices to clients, the newest first, with totals of all that fit the filters. With `invoice_id`, one invoice with its lines and payments. A `draft` asks for nothing yet; `sent` means issued, not that it was emailed, which `last_sent_at` says.';
    }

    protected function module(): string
    {
        return 'invoicing';
    }

    protected function permissions(): array
    {
        return ['invoicing.view'];
    }

    protected function fields(): array
    {
        return [
            'invoice_id' => self::text('Only this one, with its lines.'),
            'search' => self::text('A part of its number or of the client\'s name.'),
            'status' => self::choice(['draft', 'unpaid', 'overdue', 'paid', 'void'], '`unpaid` is issued with something left to pay, `overdue` those of them whose day has passed, `void` cancelled.'),
            'contact_id' => self::text('Only for this client.'),
            'project_id' => self::text('Only for this project.'),
            'from' => self::day('Issued on this day or later.'),
            'to' => self::day('Issued on this day or before.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('invoice_id');
        if ($id === null) {
            return $api->get('invoices', ['limit' => 30, ...$input->only('cursor'), 'filter' => [
                ...$input->only('search', 'status', 'contact_id', 'project_id'),
                'issued_on' => array_filter(['from' => $input->text('from'), 'to' => $input->text('to')]),
            ]]);
        }

        $invoice = array_intersect_key($api->get("invoices/{$id}")['data'], array_flip(self::SHOWN));
        foreach ($invoice['items'] as $index => $line) {
            // There can be a thousand of them, and `save_invoice` asks for none.
            $invoice['items'][$index] = ['line' => $index + 1, ...array_diff_key($line, ['time_entry_ids' => true]), 'time_entries' => count($line['time_entry_ids']) ?: null];
        }

        return ['data' => $invoice];
    }
}
