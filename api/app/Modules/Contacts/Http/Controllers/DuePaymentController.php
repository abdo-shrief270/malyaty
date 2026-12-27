<?php

namespace App\Modules\Contacts\Http\Controllers;

use App\Modules\Contacts\Actions\LinkDuePayment;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Actions\RemoveDuePayment;
use App\Modules\Contacts\Http\Requests\SettleDueRequest;
use App\Modules\Contacts\Http\Resources\DueResource;
use App\Modules\Contacts\Models\Due;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class DuePaymentController
{
    public function store(SettleDueRequest $request, string $id, RecordDuePayment $record, LinkDuePayment $link): JsonResponse
    {
        // Also one that another module made: what is paid of it is settled here.
        $due = Due::query()->findOrFail($id);
        Gate::authorize('update', $due);
        Gate::authorize('create', Transaction::class);
        if ($request->isLink()) {
            Gate::authorize('viewAny', Transaction::class);
        }

        $payment = $request->isLink()
            ? $link->handle($due, $request->transactionId(), $request->amount())
            : $record->handle($due, $request->fields());

        return DueResource::one($due->refresh())->additional(['meta' => ['payment_id' => $payment->id]])->response()->setStatusCode(201);
    }

    public function destroy(string $id, string $payment, RemoveDuePayment $remove): Response
    {
        $due = Due::query()->findOrFail($id);
        $payment = strtolower($payment);
        Gate::authorize('removePayment', [$due, $due->payments()->with('transaction')->find($payment)]);
        $remove->handle($due, $payment);

        return response()->noContent();
    }
}
