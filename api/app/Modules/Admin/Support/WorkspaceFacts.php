<?php

namespace App\Modules\Admin\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Collection;

/**
 * The reads of the panel that span workspaces, apart from the workspaces list itself. Each one switches tenancy off
 * for its queries and returns counts or loaded models. Nothing is written here.
 */
final class WorkspaceFacts
{
    public function __construct(private readonly Platform $platform) {}

    /** How many open workspaces there are. `workspaces` is not a tenant table. */
    public function openWorkspaces(): int
    {
        return Workspace::query()->count();
    }

    /**
     * How many open workspaces are on each plan, by plan id.
     *
     * @return array<string, int>
     */
    public function workspacesPerPlan(): array
    {
        return $this->platform->across(fn (): array => WorkspaceSubscription::query()
            ->where('status', WorkspaceSubscription::ACTIVE)
            ->whereIn('workspace_id', Workspace::query()->select('id'))
            ->toBase()
            ->selectRaw('plan_id, count(*) as workspaces')
            ->groupBy('plan_id')
            ->pluck('workspaces', 'plan_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all());
    }

    /** Whether any workspace is or was on the plan: its subscriptions are that workspace's history. */
    public function planWasEverUsed(string $planId): bool
    {
        return $this->platform->across(fn (): bool => WorkspaceSubscription::query()->where('plan_id', $planId)->exists());
    }

    /**
     * How many open workspaces have each module switched on, split by the plan the workspace is on:
     * `[module key][plan id] => workspaces`. A workspace without a subscription is under the empty plan id.
     *
     * @return array<string, array<string, int>>
     */
    public function workspacesPerModuleAndPlan(): array
    {
        $rows = $this->platform->across(fn () => WorkspaceModule::query()
            ->where('workspace_modules.enabled', true)
            ->whereIn('workspace_modules.workspace_id', Workspace::query()->select('id'))
            ->toBase()
            ->selectRaw('workspace_modules.module_key, count(*) as workspaces')
            ->selectSub(
                WorkspaceSubscription::query()->select('plan_id')
                    ->whereColumn('workspace_subscriptions.workspace_id', 'workspace_modules.workspace_id')
                    ->where('workspace_subscriptions.status', WorkspaceSubscription::ACTIVE)
                    ->limit(1),
                'plan_id',
            )
            ->groupBy('workspace_modules.module_key', 'plan_id')
            ->get());

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row->module_key][(string) $row->plan_id] = (int) $row->workspaces;
        }

        return $counts;
    }

    /**
     * The memberships of a user, in open and closed workspaces, each with its workspace and role, oldest first.
     *
     * @return Collection<int, WorkspaceMember>
     */
    public function membershipsOf(User $user): Collection
    {
        return $this->platform->across(fn (): Collection => WorkspaceMember::query()
            ->where('user_id', $user->id)
            ->with(['workspace' => fn ($workspace) => $workspace->withTrashed(), 'role'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get());
    }
}
