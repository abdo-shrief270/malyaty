<?php

namespace App\Modules\Zakat;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatProfile;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class ZakatServiceProvider extends ServiceProvider
{
    /** The system category payments are recorded in. */
    public const string CATEGORY = 'zakat';

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['zakat_profile' => ZakatProfile::class, 'zakat_calculation' => ZakatCalculation::class]);

        // The one that personal and freelance workspaces have from the start, under "Zakat and charity".
        $this->app->make(SystemCategories::class)->define(new SystemCategory(self::CATEGORY, Category::EXPENSE, 'categories::defaults.zakat', 'hand-coins', '#0B6B45', 'needs'));

        // Where it is missing it is made when the module is switched on, and not with the first payment: everybody reads the list and the log, and
        // a category that appears would tell them that somebody paid zakat from an account only they see.
        WorkspaceModule::saved(function (WorkspaceModule $row): void {
            if ($row->module_key === 'zakat' && $row->enabled) {
                // Afterwards, because the switch holds the workspace's row, which every new category waits for.
                DB::afterCommit(fn () => $this->app->make(WorkspaceContext::class)->runAs($row->workspace_id, fn () => $this->app->make(EnsureSystemCategory::class)->handle(self::CATEGORY)));
            }
        });
    }
}
