<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Invoicing\Models\InvoiceWork;
use App\Modules\Projects\Support\InvoiceSource;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * What projects and time tracking are told about invoices.
 *
 * @phpstan-import-type WorkInvoice from InvoiceSource
 */
final class WorkOnInvoices implements InvoiceSource
{
    public function ofMilestones(array $ids): array
    {
        return self::of('milestone_id', $ids);
    }

    public function ofTime(array $ids): array
    {
        return self::of('time_entry_id', $ids);
    }

    public function timeEntryIds(): Builder
    {
        return InvoiceWork::query()->held()->whereNotNull('time_entry_id')->select('time_entry_id')->toBase();
    }

    /**
     * @param  'milestone_id'|'time_entry_id'  $column
     * @param  list<string>  $ids
     * @return array<string, WorkInvoice>
     */
    private static function of(string $column, array $ids): array
    {
        $invoices = [];
        foreach (InvoiceWork::query()->held()->whereIn($column, $ids)->with('invoice')->get() as $work) {
            $invoices[(string) $work->getAttribute($column)] = $work->invoice->only(['id', 'number', 'status', 'due_on']);
        }

        /** @var array<string, WorkInvoice> $invoices */
        return $invoices;
    }
}
