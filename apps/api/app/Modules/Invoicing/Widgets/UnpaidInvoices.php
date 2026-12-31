<?php

namespace App\Modules\Invoicing\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Invoicing\Http\Resources\InvoiceResource;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\InvoiceTotals;

/** `UnpaidInvoicesWidget` in the contract. */
final class UnpaidInvoices implements WidgetSource
{
    public function __construct(private readonly InvoiceTotals $totals) {}

    public function data(): mixed
    {
        $unpaid = InvoiceResource::forList(Invoice::query())->whereIn('status', Invoice::UNPAID)->orderBy('due_on')->orderBy('id')->limit(5)->get();

        return ['data' => InvoiceResource::collection($unpaid), 'meta' => ['totals' => $this->totals->of(Invoice::query())]];
    }
}
