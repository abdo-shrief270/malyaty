<?php

namespace App\Modules\Scheduled\Listeners;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ScheduledBook;

/** An account was hidden or shared, and everything that repeats on it with it, whoever made it. Not queued: all of it changes together. */
final class FollowAccount
{
    public function __construct(private readonly ScheduledBook $book) {}

    public function handle(AccountVisibilityChanged $event): void
    {
        $this->book->takeTurn();
        // Every row of the account, deleted ones too: no visibleTo().
        ScheduledItem::query()->withTrashed()->where('account_id', $event->account->id)
            ->update(['visibility' => $event->account->visibility, 'owner_user_id' => $event->account->owner_user_id]);
    }
}
