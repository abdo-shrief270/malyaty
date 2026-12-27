<?php

namespace App\Modules\Contacts\Policies;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * The same rule with keys of their own. It answers for the member's rights only, also for a due that another module
 * made: `update` decides about its attachments too, and a vendor bill has some. That such a due is not changed here is
 * said by Support\DueBook, with a code of its own.
 */
final class DuePolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'dues';
    }

    /**
     * Whoever may change the due, and whoever may change the transaction: the payment keeps that one from being changed, and
     * it can be somebody else who tied the two.
     *
     * @param  DuePayment|null  $payment  null when the due has no such payment, which is said only to who may change the due
     */
    public function removePayment(Authenticatable $user, Due $due, ?DuePayment $payment): bool
    {
        return $this->update($user, $due) || ($payment !== null && Gate::forUser($user)->allows('update', $payment->transaction));
    }
}
