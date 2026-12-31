<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceItem;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Models\InvoiceWork;
use App\Modules\Invoicing\Support\ItemAssembler;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\MilestoneBilling;
use Illuminate\Support\Facades\DB;

/**
 * Writes a draft or changes one. It takes the work on it at once, so that nothing gets on two drafts.
 *
 * @phpstan-import-type Input from ItemAssembler
 */
final class SaveInvoice
{
    public function __construct(
        private readonly DueBook $dues,
        private readonly EntryContacts $contacts,
        private readonly MilestoneBilling $projects,
        private readonly ItemAssembler $items,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  Invoice|null  $invoice  null for a new one, which needs `items` and `project_id` or `contact_id`
     * @param  array{project_id?: string|null, contact_id?: string, currency?: string, number?: string|null, issued_on?: string|null, due_on?: string|null, language?: string, notes?: string|null, discount?: Money|null, items?: list<Input>}  $data  only what changes
     */
    public function handle(?Invoice $invoice, array $data): Invoice
    {
        return DB::transaction(function () use ($invoice, $data): Invoice {
            $this->dues->takeTurn();
            if ($invoice === null) {
                $settings = InvoiceSettings::current();
                $invoice = new Invoice([
                    'created_by' => $this->context->userId(), 'currency' => $this->context->requireWorkspace()->baseCurrency(),
                    'language' => $settings->default_language, 'notes' => $settings->default_notes,
                ]);
            } else {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                Refused::unlessDraft($invoice);
            }

            $project = $this->chooseClient($invoice, $data);
            $items = isset($data['items']) ? $this->items->assemble($data['items'], $project, $invoice->currency, $invoice->exists ? $invoice->id : null) : null;
            $this->setAmounts($invoice, $items, $data);
            $invoice->fill(array_intersect_key($data, array_flip(['issued_on', 'due_on', 'language', 'notes'])));
            if ($invoice->issued_on !== null && $invoice->due_on !== null && $invoice->due_on < $invoice->issued_on) {
                throw Refused::field('due_on', 'due_before_issued');
            }
            if (array_key_exists('number', $data)) {
                $this->setNumber($invoice, $data['number']);
            }
            $this->write($invoice, $items);

            return $invoice;
        });
    }

    /**
     * The client and the currency are those of the project, or chosen without one.
     *
     * @param  array<string, mixed>  $data
     */
    private function chooseClient(Invoice $invoice, array $data): ?Project
    {
        $projectId = array_key_exists('project_id', $data) ? $data['project_id'] : $invoice->project_id;
        $before = $invoice->only(['project_id', 'currency']);
        $project = null;
        if ($projectId !== null) {
            $project = $this->projects->project($projectId) ?? throw Refused::field('project_id', 'project_unknown');
            foreach (['contact_id', 'currency'] as $field) {
                if (isset($data[$field]) && $data[$field] !== $project->getAttribute($field)) {
                    throw Refused::field($field, 'comes_from_project');
                }
            }
            $invoice->fill(['project_id' => $project->id, 'contact_id' => $project->contact_id, 'currency' => $project->currency]);
        } else {
            $contactId = $data['contact_id'] ?? $invoice->contact_id ?? throw Refused::field('contact_id', 'client_needed');
            $invoice->fill(['project_id' => null, 'contact_id' => $this->contacts->one($contactId, current: $invoice->contact_id)->id, 'currency' => $data['currency'] ?? $invoice->currency]);
        }
        if ($invoice->exists && ! isset($data['items']) && $invoice->only(['project_id', 'currency']) !== $before) {
            throw Refused::field('items', 'items_needed');
        }

        return $project;
    }

    /**
     * @param  list<array{item: InvoiceItem, milestone_id: string|null, time_entry_ids: list<string>}>|null  $items
     * @param  array<string, mixed>  $data
     */
    private function setAmounts(Invoice $invoice, ?array $items, array $data): void
    {
        $subtotal = $items === null ? $invoice->subtotal : ItemAssembler::sum($items, $invoice->currency);
        $discount = $data['discount'] ?? null;
        if (! array_key_exists('discount', $data) && $invoice->exists) {
            $discount = Money::of((int) $invoice->getRawOriginal('discount_amount'), $invoice->currency);
            if ($discount->isPositive() && $invoice->isDirty('currency')) {
                // A hundred pounds are not a hundred dollars.
                throw Refused::field('discount', 'discount_needed');
            }
        }
        $discount ??= Money::zero($invoice->currency);
        if ($discount->currency !== $invoice->currency) {
            throw Refused::field('discount', 'other_currency');
        }
        if ($discount->compare($subtotal) > 0) {
            throw Refused::field('discount', 'discount_too_large');
        }
        $invoice->fill(['subtotal' => $subtotal, 'discount' => $discount, 'total' => $subtotal->minus($discount)]);
    }

    private function setNumber(Invoice $invoice, ?string $number): void
    {
        if ($number === $invoice->number) {
            return;
        }
        // Whoever is taking a number now is waited for, and does not take this one after.
        $settings = InvoiceSettings::locked();
        if ($number !== null && Invoice::query()->where('number', $number)->exists()) {
            throw Refused::field('number', 'number_taken');
        }
        $settings->giveBack($invoice->number);
        $invoice->number = $number;
    }

    /**
     * @param  list<array{item: InvoiceItem, milestone_id: string|null, time_entry_ids: list<string>}>|null  $items
     */
    private function write(Invoice $invoice, ?array $items): void
    {
        $isNew = ! $invoice->exists;
        $changes = $isNew ? $invoice->only(['contact_id', 'project_id', 'number', 'currency', 'total_amount']) : ActivityLogger::changes($invoice);
        $also = $isNew ? [] : array_keys(array_filter(['notes' => $invoice->isDirty('notes'), 'items' => $items !== null]));
        if ($also !== []) {
            $changes['also_changed'] = $also;
        }
        if ($changes === []) {
            return;
        }
        $invoice->save();

        if ($items !== null) {
            // Takes the links to their work along.
            $invoice->items()->delete();
            foreach ($items as ['item' => $item, 'milestone_id' => $milestoneId, 'time_entry_ids' => $timeIds]) {
                $item->invoice_id = $invoice->id;
                $item->save();
                foreach ([['milestone_id' => $milestoneId], ...array_map(fn (string $id): array => ['time_entry_id' => $id], $timeIds)] as $work) {
                    if (array_filter($work) !== []) {
                        InvoiceWork::query()->create(['invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, ...$work]);
                    }
                }
            }
        }
        $this->activity->record($isNew ? 'invoice.created' : 'invoice.updated', $invoice, $changes);
    }
}
