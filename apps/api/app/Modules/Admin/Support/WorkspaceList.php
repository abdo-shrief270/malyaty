<?php

namespace App\Modules\Admin\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;

/**
 * The workspaces list of the panel: every workspace, each with the id of its plan and the number of its active
 * members, and the limits it is close to when the list is of those. It spans workspaces, so it is built and run inside `Platform::across()`: the member and subscription
 * tables are tenant tables, and with tenancy on their scope would refuse a query without a workspace.
 */
final class WorkspaceList
{
    public const array SORTS = ['created_at', 'name'];

    public function __construct(private readonly NearLimit $nearLimit) {}

    /**
     * @param  array{search?: string|null, type?: string|null, closed?: bool|null, plan_id?: string|null, owner_id?: string|null, member_id?: string|null, near_limit?: bool|null, sort?: array{0: string, 1: 'asc'|'desc'}|null}  $filters
     * @return Builder<Workspace>
     */
    public function query(array $filters): Builder
    {
        // Closed workspaces are in the list: the panel is where they are restored.
        $query = Workspace::withTrashed()
            ->select('workspaces.*')
            ->selectSub(
                WorkspaceMember::query()->selectRaw('count(*)')
                    ->whereColumn('workspace_members.workspace_id', 'workspaces.id')
                    ->where('workspace_members.status', WorkspaceMember::ACTIVE),
                'members_count',
            )
            ->selectSub($this->activeSubscriptions()->select('plan_id')->whereColumn('workspace_subscriptions.workspace_id', 'workspaces.id')->limit(1), 'plan_id')
            ->with(['owner' => fn ($owner) => $owner->withTrashed()]);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = Like::contains($search);
            $query->where(fn (Builder $query) => $query
                ->where('workspaces.name', 'ilike', $like)
                ->orWhereIn('workspaces.owner_id', User::withTrashed()->select('id')->where(
                    fn (Builder $owner) => $owner->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like),
                )));
        }

        if (($filters['type'] ?? null) !== null) {
            $query->where('workspaces.type', $filters['type']);
        }
        if (($filters['closed'] ?? null) !== null) {
            $filters['closed'] ? $query->whereNotNull('workspaces.deleted_at') : $query->whereNull('workspaces.deleted_at');
        }
        if (($filters['owner_id'] ?? null) !== null) {
            $query->where('workspaces.owner_id', $filters['owner_id']);
        }
        if (($filters['plan_id'] ?? null) !== null) {
            $query->whereIn('workspaces.id', $this->activeSubscriptions()->select('workspace_id')->where('plan_id', $filters['plan_id']));
        }
        if (($filters['member_id'] ?? null) !== null) {
            $query->whereIn('workspaces.id', WorkspaceMember::query()->select('workspace_id')->where('user_id', $filters['member_id']));
        }
        if (($filters['near_limit'] ?? null) !== null) {
            // Found first, in a query of its own: inside this one PostgreSQL may look for them again for every workspace.
            $near = $this->nearLimit->byWorkspace();
            $query->whereRaw($filters['near_limit'] ? 'workspaces.id = any(?)' : 'workspaces.id <> all(?)', ['{'.implode(',', array_keys($near)).'}']);
            if ($filters['near_limit']) {
                $query->selectRaw('?::jsonb -> workspaces.id::text as near_limits', [json_encode((object) $near)]);
            }
        }

        [$column, $direction] = $filters['sort'] ?? ['created_at', 'desc'];

        return $query->orderBy('workspaces.'.(in_array($column, self::SORTS, true) ? $column : 'created_at'), $direction);
    }

    /**
     * @return Builder<WorkspaceSubscription>
     */
    private function activeSubscriptions(): Builder
    {
        return WorkspaceSubscription::query()->where('workspace_subscriptions.status', WorkspaceSubscription::ACTIVE);
    }
}
