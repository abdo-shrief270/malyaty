<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Contacts\Models\DuePayment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * `DuePayment` in the contract. The due is everybody's and the transaction may not be: whoever does not see that one gets
 * the amount, the day and the status, and nothing that says where the money was or whose it is.
 */
final class DuePaymentResource
{
    /**
     * @param  Collection<int, DuePayment>  $payments  with `transaction` and `creator`
     * @param  bool  $mayRemove  the caller may change the due
     * @return list<array<string, mixed>>
     */
    public static function of(Collection $payments, bool $mayRemove): array
    {
        return array_values($payments->map(function (DuePayment $payment) use ($mayRemove): array {
            $isHidden = Gate::denies('view', $payment->transaction);

            return [
                'id' => $payment->id,
                'amount' => $payment->amount,
                'occurred_on' => $payment->transaction->occurred_on,
                'status' => $payment->transaction->status,
                'is_hidden' => $isHidden,
                'transaction_id' => $isHidden ? null : $payment->transaction_id,
                'created_by' => $isHidden || $payment->creator === null ? null : ['id' => $payment->creator->id, 'name' => $payment->creator->name],
                'created_at' => $isHidden ? null : $payment->created_at->toIso8601ZuluString(),
                'can' => ['remove' => $mayRemove],
            ];
        })->all());
    }
}
