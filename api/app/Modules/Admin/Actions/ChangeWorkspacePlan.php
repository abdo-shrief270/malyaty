<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Actions\SubscribeWorkspace;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Puts a workspace on another plan. The change itself is the Entitlements module's: it ends the old subscription,
 * writes the workspace's own activity log and rebuilds the members' capabilities.
 */
final class ChangeWorkspacePlan
{
    public function __construct(
        private readonly Platform $platform,
        private readonly SubscribeWorkspace $subscribe,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly CapabilitiesCache $capabilities,
        private readonly AdminAudit $audit,
    ) {}

    /** @return bool false when the workspace was on this plan already */
    public function handle(User $admin, Workspace $workspace, Plan $plan): bool
    {
        $changed = $this->platform->within($workspace, $admin, fn (): bool => DB::transaction(function () use ($admin, $workspace, $plan): bool {
            // As in SubscribeWorkspace, and already here: the plan it was on is read for the audit log, and has to be the
            // one that this change ends.
            Workspace::withTrashed()->lockForUpdate()->findOrFail($workspace->id);
            $this->entitlements->forget();

            $before = $this->entitlements->plan();
            if ($before->id === $plan->id) {
                return false;
            }

            $this->subscribe->handle($plan);
            $this->audit->record($admin, 'workspace.plan_changed', $workspace, ['plan' => ['old' => $before->key, 'new' => $plan->key]]);

            return true;
        }));

        // The Entitlements action drops the cached capabilities before this transaction commits, so a member's request
        // in between could cache the old state again. Dropped once more now that the change is there to read.
        if ($changed) {
            $this->capabilities->forgetWorkspace($workspace->id);
        }

        return $changed;
    }
}
