<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Puts an account away. It keeps its balance and its entries and takes no new ones. UpdateAccount restores it. */
final class ArchiveAccount
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(Account $account): Account
    {
        return DB::transaction(function () use ($account): Account {
            // Waits for entries that are being recorded in it right now, and keeps new ones out.
            $account = Account::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($account->id);
            if (! $account->is_archived) {
                $account->is_archived = true;
                $this->activity->record('account.archived', $account);
                $account->save();
            }

            return $account;
        });
    }
}
