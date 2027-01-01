<?php

namespace App\Modules\Branches;

use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Support\EntryBranches;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class BranchesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['branch' => Branch::class]);

        $this->app->make(Dimensions::class)->register('branch_id', fn (array $ids, array $current) => $this->app->make(EntryBranches::class)->many($ids));
    }
}
