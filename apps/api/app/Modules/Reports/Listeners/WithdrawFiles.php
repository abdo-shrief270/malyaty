<?php

namespace App\Modules\Reports\Listeners;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Reports\Actions\WithdrawExports;

/** Not queued: an account is not private while its name and its numbers can still be downloaded. */
final class WithdrawFiles
{
    public function __construct(private readonly WithdrawExports $withdraw) {}

    public function handle(AccountVisibilityChanged $event): void
    {
        if ($event->account->isPrivate()) {
            $this->withdraw->handle((string) $event->account->owner_user_id);
        }
    }
}
