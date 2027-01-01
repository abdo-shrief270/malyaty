<?php

namespace App\Modules\Branches\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Says which accounts belong to a branch, as far as the acting member sees them: a private account of somebody else stays where it
 * is. Each one that comes or goes has to be one the member may change. What was recorded stays as it is.
 */
final class SetBranchAccounts
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  list<string>  $accountIds
     */
    public function handle(Branch $branch, array $accountIds): void
    {
        DB::transaction(function () use ($branch, $accountIds): void {
            // Two lists for one branch take turns, or both would stay. Who records for it holds the accounts first and then the branch: that
            // is a key share, which waits for none of this. Then the accounts, in the order in which their balances are locked.
            $branch = Branch::query()->lock('for no key update')->findOrFail($branch->id);
            $accounts = Account::query()->visibleTo((string) $this->context->userId())
                ->where(fn (Builder $any) => $any->whereKey($accountIds)->orWhere('branch_id', $branch->id))
                ->orderBy('id')->lock('for no key update')->get()->keyBy('id');
            $unknown = array_filter($accountIds, fn (string $id) => ! $accounts->has($id));
            if ($unknown !== []) {
                throw ApiException::unprocessable('validation_failed', details: ['fields' => array_fill_keys(
                    array_map(fn (int $at) => "account_ids.{$at}", array_keys($unknown)),
                    [(string) __('branches::errors.account_unknown')],
                )]);
            }

            foreach ($accounts as $account) {
                $branchId = in_array($account->id, $accountIds, true) ? $branch->id : null;
                if ($account->branch_id === $branchId) {
                    continue;
                }
                if ($branchId !== null && $branch->is_archived) {
                    throw Refused::conflict('branch_is_archived');
                }
                Gate::authorize('update', $account);
                $account->forceFill(['branch_id' => $branchId]);
                // On the account and not on the branch: what happens to a private one is its owner's to read.
                $this->activity->record('account.branch_changed', $account, ActivityLogger::changes($account));
                $account->save();
            }
        });
    }
}
