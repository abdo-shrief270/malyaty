<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\WorkspaceAllowance;
use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives one workspace more of a metric than its plan has, until a day or until it is taken back. Giving again replaces what was
 * given before. It counts from the next request on (WorkspaceEntitlements::limit()). Only the panel says so: it is not in the
 * workspace's own activity log, where its members would read it.
 */
final class GiveAllowance
{
    public function __construct(
        private readonly Platform $platform,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Workspace $workspace, string $metric, int $amount, ?string $until, string $reason): void
    {
        $this->platform->within($workspace, $admin, fn () => DB::transaction(function () use ($admin, $workspace, $metric, $amount, $until, $reason): void {
            // In turn with another allowance and with a change of the plan.
            Workspace::withTrashed()->lockForUpdate()->findOrFail($workspace->id);
            $this->entitlements->forget();
            if ($until !== null && $until < Carbon::now($workspace->timezone)->toDateString()) {
                throw ValidationException::withMessages(['until' => __('admin::validation.until_passed')]);
            }
            if (! in_array($metric, Metrics::CHECKED, true) || $this->entitlements->plan()->limit($metric) === null) {
                throw ApiException::unprocessable('metric_not_limited', __('admin::errors.metric_not_limited'), ['metric' => $metric]);
            }

            WorkspaceAllowance::query()->firstOrNew(['metric' => $metric])
                ->fill(['amount' => $amount, 'until' => $until, 'reason' => $reason, 'given_by' => $admin->id])
                // Also when it says the same as before: `updated_at` is when it was given.
                ->touch();
            $this->audit->record($admin, 'workspace.allowance_given', $workspace, ['metric' => $metric, 'amount' => $amount, 'until' => $until, 'reason' => $reason]);
        }));
        $this->entitlements->forget();
    }
}
