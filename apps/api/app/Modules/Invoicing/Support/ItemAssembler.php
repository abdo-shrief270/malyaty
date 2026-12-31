<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Invoicing\Models\InvoiceItem;
use App\Modules\Invoicing\Models\InvoiceWork;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\MilestoneBilling;
use App\Modules\Projects\Support\WorkPrice;

/**
 * Makes the items of a draft out of what a client sent: checks the milestones and the time on them and holds those, and
 * calculates the amounts. Inside the transaction of SaveInvoice, which has taken the turn and holds the invoice and the project.
 *
 * @phpstan-type Input array{description: string, quantity?: numeric-string|null, unit_amount?: Money|null, milestone_id?: string|null, time_entry_ids?: list<string>}
 */
final class ItemAssembler
{
    public function __construct(private readonly MilestoneBilling $milestones, private readonly BillableWork $work) {}

    /**
     * @param  list<Input>  $input
     * @param  string|null  $invoiceId  the draft they are for, whose own work is free for it
     * @return list<array{item: InvoiceItem, milestone_id: string|null, time_entry_ids: list<string>}> not stored yet
     */
    public function assemble(array $input, ?Project $project, string $currency, ?string $invoiceId): array
    {
        $milestoneIds = array_values(array_filter(array_column($input, 'milestone_id')));
        $timeIds = array_merge(...array_column($input, 'time_entry_ids'));
        $milestones = $project === null ? collect() : $this->milestones->hold($project, $milestoneIds);
        $time = $project === null ? [] : $this->work->holdTime($timeIds);
        $this->ensureFree($milestoneIds, $timeIds, $invoiceId);

        $items = $problems = $used = [];
        foreach ($input as $index => $data) {
            $milestone = isset($data['milestone_id']) ? $milestones->get($data['milestone_id']) : null;
            $entryIds = $data['time_entry_ids'] ?? [];
            $entries = array_intersect_key($time, array_flip($entryIds));
            $isGood = fn (array $entry): bool => $entry['project_id'] === $project?->id && $entry['is_billable'];
            $problem = match (true) {
                isset($data['milestone_id']) && $entryIds !== [] => ['time_entry_ids', 'one_kind_of_work'],
                isset($data['milestone_id']) && $project === null => ['milestone_id', 'work_needs_project'],
                $entryIds !== [] && $project === null => ['time_entry_ids', 'work_needs_project'],
                isset($data['milestone_id']) && $milestone === null => ['milestone_id', 'milestone_unknown'],
                count($entries) !== count($entryIds) || ! array_all($entries, $isGood) => ['time_entry_ids', 'time_unknown'],
                array_intersect($used, [$milestone?->id, ...$entryIds]) !== [] => [$milestone === null ? 'time_entry_ids' : 'milestone_id', 'work_twice'],
                default => null,
            };
            $used = [...$used, ...array_filter([$milestone?->id]), ...$entryIds];

            $quantity = $entryIds === [] ? $data['quantity'] ?? '1' : WorkPrice::hours((int) array_sum(array_column($entries, 'minutes')));
            $unit = $data['unit_amount'] ?? $milestone->amount ?? ($entryIds === [] ? null : $project?->hourly_rate);
            $amount = $unit === null ? null : WorkPrice::of($quantity, $unit);
            $problem ??= match (true) {
                $unit === null => ['unit_amount', 'price_needed'],
                $unit->currency !== $currency => ['unit_amount', 'other_currency'],
                $amount === null => ['unit_amount', 'amount_too_large'],
                default => null,
            };
            if ($problem !== null) {
                $problems["items.{$index}.{$problem[0]}"] = $problem[1];
            } elseif ($unit !== null && $amount !== null) {
                $items[] = [
                    'item' => new InvoiceItem(['position' => $index, 'description' => $data['description'], 'quantity' => $quantity, 'unit_amount' => $unit->amount, 'amount' => $amount->amount]),
                    'milestone_id' => $milestone?->id,
                    'time_entry_ids' => $entryIds,
                ];
            }
        }

        return $problems === [] ? $items : throw Refused::fields($problems);
    }

    /**
     * @param  list<array{item: InvoiceItem, milestone_id: string|null, time_entry_ids: list<string>}>  $items
     */
    public static function sum(array $items, string $currency): Money
    {
        // A hundred of them at most, so the sum itself always fits.
        $sum = array_sum(array_map(fn (array $item): int => $item['item']->amount, $items));

        return $sum <= Due::MAX_AMOUNT ? Money::of($sum, $currency) : throw Refused::field('items', 'amount_too_large');
    }

    /**
     * @param  list<string>  $milestoneIds
     * @param  list<string>  $timeIds
     *
     * @throws ApiException `409 work_already_invoiced`. The unique indexes would say it too, but not in words
     */
    private function ensureFree(array $milestoneIds, array $timeIds, ?string $invoiceId): void
    {
        if ($milestoneIds === [] && $timeIds === []) {
            return;
        }
        $taken = InvoiceWork::query()->held()->where(fn ($any) => $any->whereIn('milestone_id', $milestoneIds)->orWhereIn('time_entry_id', $timeIds));
        if ($invoiceId !== null) {
            $taken->where('invoice_id', '<>', $invoiceId);
        }
        if ($taken->exists()) {
            throw Refused::conflict('work_already_invoiced');
        }
    }
}
