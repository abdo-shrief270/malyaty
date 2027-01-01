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
use Illuminate\Support\Facades\DB;

/** Takes back what a workspace got on top of its plan. What it used already stays used. */
final class RemoveAllowance
{
    public function __construct(
        private readonly Platform $platform,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Workspace $workspace, string $metric): void
    {
        if (! in_array($metric, Metrics::CHECKED, true)) {
            throw ApiException::notFound();
        }

        $this->platform->within($workspace, $admin, fn () => DB::transaction(function () use ($admin, $workspace, $metric): void {
            // In turn with GiveAllowance: the row is not taken away while that one writes it.
            Workspace::withTrashed()->lockForUpdate()->findOrFail($workspace->id);
            $allowance = WorkspaceAllowance::query()->where('metric', $metric)->lockForUpdate()->first() ?? throw ApiException::notFound();
            $allowance->delete();
            $this->audit->record($admin, 'workspace.allowance_removed', $workspace, ['metric' => $metric, 'amount' => $allowance->amount, 'until' => $allowance->until]);
        }));
        $this->entitlements->forget();
    }
}
