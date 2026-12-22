<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Admin\Support\WorkspaceFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a plan nobody uses. The default plan stays, and so does a plan that a workspace is or was on: its
 * subscriptions are that workspace's history, and the database keeps them from pointing at nothing.
 */
final class DeletePlan
{
    public function __construct(
        private readonly WorkspaceFacts $facts,
        private readonly PlanDirectory $plans,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Plan $plan): void
    {
        if ($plan->is_default) {
            throw ApiException::conflict('plan_is_default', __('admin::errors.plan_is_default'));
        }
        if ($this->facts->planWasEverUsed($plan->id)) {
            throw ApiException::conflict('plan_in_use', __('admin::errors.plan_in_use'), [
                'workspaces' => $this->facts->workspacesPerPlan()[$plan->id] ?? 0,
            ]);
        }

        DB::transaction(function () use ($admin, $plan): void {
            $this->audit->record($admin, 'plan.deleted', $plan, ['name' => $plan->name]);
            $plan->delete();
        });

        $this->plans->forget();
    }
}
