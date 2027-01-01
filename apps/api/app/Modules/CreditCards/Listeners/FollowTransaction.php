<?php

namespace App\Modules\CreditCards\Listeners;

use App\Modules\CreditCards\Jobs\RememberPaid;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\Transactions\Events\TransactionEffectChanged;

/**
 * Something else counts on a card now, so one of its statements can be paid, or is not any more. It writes nothing here: the accounts of a bulk
 * action are not held in an order of ours. What people read does not wait for the job. Also while the module is off.
 */
final class FollowTransaction
{
    public function handle(TransactionEffectChanged $event): void
    {
        if ($event->before === null && $event->after?->change->isNegative()) {
            // One more purchase pays nothing.
            return;
        }
        $accountIds = array_unique(array_filter([$event->before?->accountId, $event->after?->accountId]));
        foreach (CardStatement::query()->whereIn('account_id', $accountIds)->distinct()->pluck('account_id') as $accountId) {
            RememberPaid::dispatch($event->transaction->workspace_id, $accountId)->afterCommit();
        }
    }
}
