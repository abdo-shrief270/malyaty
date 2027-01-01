<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;

/** What the tools about invoices say on their cards, from `Invoice` of the API. */
final class InvoiceCards
{
    /**
     * All that is on it.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function whole(Card $card, array $invoice, InnerApi $api): Card
    {
        $card->row('invoice', $invoice['number'])->row('contact', $invoice['contact']['name'])->row('project', $invoice['project']['name'] ?? null);
        self::lines($card, $invoice, $api);

        return $card->row('discount', $invoice['discount']['amount'] === 0 ? null : $invoice['discount'], 'money')
            ->row('date', $invoice['issued_on'], 'date')
            ->row('due_on', $invoice['due_on'], 'date')
            ->row('language', $invoice['language'], 'choice')
            ->row('notes', $invoice['notes']);
    }

    /** @param  array<string, mixed>  $invoice */
    public static function lines(Card $card, array $invoice, InnerApi $api): void
    {
        $hasStages = array_filter(array_column($invoice['items'], 'milestone_id')) !== [];
        $stages = $hasStages ? array_column($api->get('projects/'.$invoice['project']['id'])['data']['milestones'], 'title', 'id') : [];
        foreach ($invoice['items'] as $line) {
            $isTime = $line['time_entry_ids'] !== [];
            $card->row('line', $line['description'])->row('stage', $stages[$line['milestone_id'] ?? ''] ?? null);
            if ($isTime || $line['quantity'] !== '1') {
                $card->row($isTime ? 'hours' : 'quantity', $line['quantity'])->row($isTime ? 'hourly_rate' : 'price', $line['unit_amount'], 'money');
            }
            $card->row('amount', $line['amount'], 'money');
        }
    }

    /**
     * Its lines as they can be compared: each change writes them anew, and the time on them in any order.
     *
     * @param  array<string, mixed>  $invoice
     * @return list<array<string, mixed>>
     */
    public static function comparable(array $invoice): array
    {
        return array_map(function (array $line): array {
            sort($line['time_entry_ids']);

            return $line;
        }, array_values($invoice['items']));
    }
}
