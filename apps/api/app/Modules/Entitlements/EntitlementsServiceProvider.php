<?php

namespace App\Modules\Entitlements;

use App\Modules\Entitlements\Listeners\StartDefaultPlan;
use App\Modules\Entitlements\Listeners\SwitchOnPersonaModules;
use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Entitlements\Support\PlanQuota;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Tenancy\Events\WorkspaceCreated;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class EntitlementsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request or job: what they remember belongs to the workspace bound at the time.
        $this->app->scoped(WorkspaceEntitlements::class);
        $this->app->singleton(Metrics::class, function (): Metrics {
            $metrics = new Metrics;
            // Members and open invitations both hold a seat.
            $metrics->countUsing('members', fn (): int => WorkspaceMember::query()->count());

            return $metrics;
        });

        // The Kernel's contracts, which every module asks instead of this module.
        $this->app->bind(ModuleGate::class, WorkspaceEntitlements::class);
        $this->app->bind(Quota::class, PlanQuota::class);
    }

    public function boot(): void
    {
        Event::listen(WorkspaceCreated::class, StartDefaultPlan::class);
        Event::listen(WorkspaceCreated::class, SwitchOnPersonaModules::class);
    }
}
