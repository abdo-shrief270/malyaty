<?php

namespace App\Modules\Branches\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

/** Deletes a branch that nothing points at. One with a history is archived instead. */
final class DeleteBranch
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(Branch $branch): void
    {
        DB::transaction(function () use ($branch): void {
            // Waits for what is being recorded for it right now, and keeps new rows out (EntryBranches, SetBranchAccounts).
            $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            // Every row counts, also a private one: the answer says only that there is something.
            if (Transaction::query()->withTrashed()->where('branch_id', $branch->id)->exists() || Account::query()->where('branch_id', $branch->id)->exists()) {
                throw Refused::conflict('branch_in_use');
            }

            $this->activity->record('branch.deleted', $branch, $branch->only(['name', 'code']));
            $branch->delete();
        });
    }
}
