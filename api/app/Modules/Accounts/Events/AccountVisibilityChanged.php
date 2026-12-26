<?php

namespace App\Modules\Accounts\Events;

use App\Modules\Accounts\Models\Account;

/**
 * An account became private or shared. For modules whose rows follow the visibility of their account: a transaction on a
 * private account is private (docs/01-architecture.md §3). `$account->visibility` and `$account->owner_user_id` are the
 * new values.
 *
 * Raised inside the transaction that changes the account, which holds the account's row `for update`: every entry that
 * was being recorded in it (Support\EntryAccounts) is committed and can be seen, and no new one comes in. So the
 * listener must not be queued, and must reach every row of the account, also other members': an exception undoes all of it.
 */
final readonly class AccountVisibilityChanged
{
    public function __construct(public Account $account) {}
}
