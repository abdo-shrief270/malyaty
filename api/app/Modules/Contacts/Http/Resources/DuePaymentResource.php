<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * `DuePayment` in the contract. The due is everybody's and the transaction may not be: whoever does not see that one gets
 * the amount, the day, the status and when it was tied to the due, and neither the transaction nor the account or the person.
 */
final class DuePaymentResource
{
    /**
     * @param  Collection<int, DuePayment>  $payments  with `transaction` and `creator`
     * @return list<array<string, mixed>>
     */
    public static function of(Due $due, Collection $payments): array
    {
        return array_values($payments->map(function (DuePayment $payment) use ($due): array {
            $isHidden = Gate::denies('view', $payment->transaction);

            return [
                'id' => $payment->id,
                'amount' => $payment->amount,
                'occurred_on' => $payment->transaction->occurred_on,
                'status' => $payment->transaction->status,
                'is_hidden' => $isHidden,
                'transaction_id' => $isHidden ? null : $payment->transaction_id,
                'created_by' => $isHidden || $payment->creator === null ? null : ['id' => $payment->creator->id, 'name' => $payment->creator->name],
                'created_at' => $payment->created_at->toIso8601ZuluString(),
                'can' => ['remove' => Gate::allows('removePayment', [$due, $payment])],
            ];
        })->all());
    }
}
