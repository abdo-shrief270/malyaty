<?php

namespace App\Modules\Entitlements\Actions;

use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Puts the bound workspace on a plan. The plan it was on ends and stays as history. Modules the new plan lacks stay
 * switched on in the workspace's settings, but are off until a plan includes them again; no data is deleted.
 */
final class SubscribeWorkspace
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly CapabilitiesCache $cache,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(Plan $plan): WorkspaceSubscription
    {
        $subscription = DB::transaction(function () use ($plan): WorkspaceSubscription {
            // Two changes at once take turns. Without the lock both would end the same plan and start one of their own,
            // and the database allows one active plan. A closed workspace changes plan too.
            Workspace::withTrashed()->lockForUpdate()->findOrFail($this->context->requireId());

            $current = WorkspaceSubscription::query()->where('status', WorkspaceSubscription::ACTIVE)->first();
            if ($current !== null && $current->plan_id === $plan->id) {
                return $current;
            }

            $current?->update(['status' => WorkspaceSubscription::ENDED, 'ends_at' => now()]);
            $subscription = WorkspaceSubscription::query()->create(['plan_id' => $plan->id, 'status' => WorkspaceSubscription::ACTIVE, 'started_at' => now()]);
            $this->activity->record('subscription.started', $subscription, ['plan' => $plan->key]);

            return $subscription;
        });

        $this->entitlements->forget();
        $this->cache->forgetWorkspace($this->context->requireId());

        return $subscription;
    }
}
