<?php

namespace App\Modules\Invoicing\Http\Controllers;

use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Invoicing\Actions\DeleteInvoice;
use App\Modules\Invoicing\Actions\SaveInvoice;
use App\Modules\Invoicing\Http\Requests\ListInvoicesRequest;
use App\Modules\Invoicing\Http\Requests\SaveInvoiceRequest;
use App\Modules\Invoicing\Http\Resources\InvoiceResource;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\InvoiceTotals;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class InvoiceController
{
    public function index(ListInvoicesRequest $request, ExchangeRates $rates, InvoiceTotals $totals): JsonResponse
    {
        Gate::authorize('viewAny', Invoice::class);
        $invoices = $request->invoices($rates->today());

        return PrivateQuery::run(fn () => CursorPage::respond(InvoiceResource::forList(clone $invoices), $request, InvoiceResource::class, ['totals' => $totals->of($invoices)]));
    }

    public function show(string $id): InvoiceResource
    {
        $invoice = Invoice::query()->findOrFail($id);
        Gate::authorize('view', $invoice);

        return InvoiceResource::one($invoice);
    }

    public function store(SaveInvoiceRequest $request, SaveInvoice $save): JsonResponse
    {
        Gate::authorize('create', Invoice::class);

        return InvoiceResource::one($save->handle(null, $request->fields()))->response()->setStatusCode(201);
    }

    public function update(SaveInvoiceRequest $request, string $id, SaveInvoice $save): InvoiceResource
    {
        $invoice = Invoice::query()->findOrFail($id);
        Gate::authorize('update', $invoice);

        return InvoiceResource::one($save->handle($invoice, $request->fields()));
    }

    public function destroy(string $id, DeleteInvoice $delete): Response
    {
        $invoice = Invoice::query()->findOrFail($id);
        Gate::authorize('delete', $invoice);
        $delete->handle($invoice);

        return response()->noContent();
    }
}
