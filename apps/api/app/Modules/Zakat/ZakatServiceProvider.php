<?php

namespace App\Modules\Zakat;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Zakat\Actions\EnsureZakatCategory;
use App\Modules\Zakat\Listeners\FollowTransaction;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatProfile;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ZakatServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['zakat_profile' => ZakatProfile::class, 'zakat_calculation' => ZakatCalculation::class]);

        $this->app->make(SystemCategories::class)->define(new SystemCategory(EnsureZakatCategory::KEY, Category::EXPENSE, 'categories::defaults.zakat', 'hand-coins', '#0B6B45', 'needs'));

        Event::listen('eloquent.updated: '.Transaction::class, [FollowTransaction::class, 'updated']);

        // It is made, or chosen, when the module is switched on, and not with the first payment: everybody reads the list and the log, and
        // a category that appears would tell them that somebody paid zakat from an account only they see.
        WorkspaceModule::saved(function (WorkspaceModule $row): void {
            if ($row->module_key === 'zakat' && $row->enabled) {
                // Afterwards, because the switch holds the workspace's row, which every new category waits for.
                DB::afterCommit(fn () => $this->app->make(WorkspaceContext::class)->runAs($row->workspace_id, fn () => $this->app->make(EnsureZakatCategory::class)->handle()));
            }
        });
    }
}
