<?php

namespace App\Modules\Invoicing\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Http\Requests\SettleDueRequest;
use App\Modules\Invoicing\Actions\IssueInvoice;
use App\Modules\Invoicing\Actions\PayInvoice;
use App\Modules\Invoicing\Actions\SendInvoice;
use App\Modules\Invoicing\Actions\VoidInvoice;
use App\Modules\Invoicing\Http\Requests\SendInvoiceRequest;
use App\Modules\Invoicing\Http\Resources\InvoiceResource;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** What takes an invoice from one status to the next. All of it needs the right to change the invoice. */
final class InvoiceStatusController
{
    public function issue(string $id, IssueInvoice $issue): InvoiceResource
    {
        return InvoiceResource::one($issue->handle(self::invoice($id)));
    }

    public function send(SendInvoiceRequest $request, string $id, #[CurrentUser] User $user, SendInvoice $send): InvoiceResource
    {
        return InvoiceResource::one($send->handle(self::invoice($id), $user, $request->validated('to'), $request->validated('message'), $request->boolean('copy_me')));
    }

    public function pay(SettleDueRequest $request, string $id, PayInvoice $pay): JsonResponse
    {
        $invoice = self::invoice($id);
        Gate::authorize('create', Transaction::class);
        // One that is there already is tied at the due.
        $request->validate(['transaction_id' => ['missing']]);
        $payment = $pay->handle($invoice, $request->fields());

        return InvoiceResource::one($invoice)->additional(['meta' => ['payment_id' => $payment->id]])->response()->setStatusCode(201);
    }

    public function void(string $id, VoidInvoice $void): InvoiceResource
    {
        return InvoiceResource::one($void->handle(self::invoice($id)));
    }

    private static function invoice(string $id): Invoice
    {
        $invoice = Invoice::query()->findOrFail($id);
        Gate::authorize('update', $invoice);

        return $invoice;
    }
}
