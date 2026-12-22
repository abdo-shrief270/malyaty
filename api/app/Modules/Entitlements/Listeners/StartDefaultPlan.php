<?php

namespace App\Modules\Entitlements\Listeners;

use App\Modules\Entitlements\Actions\SubscribeWorkspace;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Tenancy\Events\WorkspaceCreated;

/** Every workspace is on a plan from its first moment (docs/00-scope.md: plans and quotas exist from day one). */
final class StartDefaultPlan
{
    public function __construct(private readonly SubscribeWorkspace $subscribe) {}

    public function handle(WorkspaceCreated $event): void
    {
        $this->subscribe->handle(Plan::default());
    }
}
