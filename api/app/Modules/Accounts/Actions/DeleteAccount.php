<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Deletes an account that nothing uses, softly. One in use is archived instead. */
final class DeleteAccount
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AccountUsage $usage,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(Account $account): void
    {
        DB::transaction(function () use ($account): void {
            // Waits for entries that are being recorded in it right now, and keeps new ones out.
            $account = Account::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($account->id);
            if ($this->usage->isUsed($account)) {
                throw ApiException::conflict('account_in_use', __('accounts::errors.account_in_use'));
            }

            $this->activity->record('account.deleted', $account, ['type' => $account->type, 'name' => $account->name]);
            $account->delete();
        });
    }
}
