<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * An account was hidden or shared: all its transactions follow, those of other members too, and the shared templates that
 * name an account that is hidden now forget it.
 *
 * Runs inside the transaction that changes the account, which holds the account's row `for update`. Whoever records or
 * changes a transaction holds that row before the transaction itself, so all of them are here or wait. The entry of the
 * account in the activity log stands for all the transactions; what was logged about them before stays as it was.
 */
final class FollowAccountVisibility
{
    public function __construct(private readonly TransactionBook $book, private readonly ActivityLogger $activity) {}

    public function handle(Account $account): void
    {
        // Every row of the account, whoever recorded it, and deleted drafts too: no visibleTo().
        Transaction::query()->withTrashed()->where('account_id', $account->id)
            ->update(['visibility' => $account->visibility, 'owner_user_id' => $account->owner_user_id]);
        $this->book->forget();

        if ($account->isPrivate()) {
            $this->forget($account->id);
        }
    }

    private function forget(string $accountId): void
    {
        $templates = TransactionTemplate::query()->whereNull('user_id')
            ->where(function ($names) use ($accountId): void {
                foreach (TransactionTemplate::ACCOUNT_FIELDS as $field) {
                    $names->orWhere("payload->{$field}", $accountId);
                }
            })
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($templates as $template) {
            $template->payload = array_filter($template->payload, fn (mixed $value, string $field) => ! (in_array($field, TransactionTemplate::ACCOUNT_FIELDS, true) && $value === $accountId), ARRAY_FILTER_USE_BOTH);
            // Without the id: this entry is for everybody.
            $this->activity->record('transaction_template.account_removed', $template);
            $template->save();
        }
    }
}
