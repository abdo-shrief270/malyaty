<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Admin\Support\WorkspaceFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a plan nobody uses. The default plan stays, and so does a plan that a workspace is or was on: its
 * subscriptions are that workspace's history, and the database keeps them from pointing at nothing.
 */
final class DeletePlan
{
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(
        private readonly WorkspaceFacts $facts,
        private readonly PlanDirectory $plans,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Plan $plan): void
    {
        try {
            DB::transaction(function () use ($admin, $plan): void {
                // Read again under a lock: since the caller read the plan, another admin may have made it the default,
                // and a workspace may have been put on it. Both wait for this lock, or this waits for them.
                $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
                if ($plan->is_default) {
                    throw ApiException::conflict('plan_is_default', __('admin::errors.plan_is_default'));
                }
                if ($this->facts->planWasEverUsed($plan->id)) {
                    throw $this->inUse($plan);
                }

                $this->audit->record($admin, 'plan.deleted', $plan, ['name' => $plan->name]);
                $plan->delete();
            });
        } catch (QueryException $e) {
            // A workspace was put on the plan a moment ago: the foreign key kept it.
            throw $e->getCode() === self::FOREIGN_KEY_VIOLATION ? $this->inUse($plan) : $e;
        }

        $this->plans->forget();
    }

    private function inUse(Plan $plan): ApiException
    {
        return ApiException::conflict('plan_in_use', __('admin::errors.plan_in_use'), [
            'workspaces' => $this->facts->workspacesPerPlan()[$plan->id] ?? 0,
        ]);
    }
}
