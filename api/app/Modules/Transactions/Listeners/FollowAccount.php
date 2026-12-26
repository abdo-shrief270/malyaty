<?php

namespace App\Modules\Transactions\Listeners;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Transactions\Actions\FollowAccountVisibility;

/** Not queued: the account and its transactions change together. */
final class FollowAccount
{
    public function __construct(private readonly FollowAccountVisibility $follow) {}

    public function handle(AccountVisibilityChanged $event): void
    {
        $this->follow->handle($event->account);
    }
}
