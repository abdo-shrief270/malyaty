<?php

namespace App\Modules\AccountData\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** The open workspaces of a user. A user-level read over workspaces, like the list of GET /workspaces. */
final class UserWorkspaces
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * Those the user owns, each with `other_members`: how many other people can open it.
     *
     * @return Collection<int, WorkspaceMember>
     */
    public function owned(User $user): Collection
    {
        return $this->context->withoutTenancy(fn () => $this->memberships($user)
            ->whereHas('workspace', fn (Builder $workspace) => $workspace->where('owner_id', $user->id))
            ->addSelect(['other_members' => WorkspaceMember::query()->from('workspace_members as others')
                ->whereColumn('others.workspace_id', 'workspace_members.workspace_id')
                ->where('others.status', WorkspaceMember::ACTIVE)
                ->where('others.user_id', '<>', $user->id)
                ->toBase()->selectRaw('count(*)')])
            ->get());
    }

    /**
     * Those of other people.
     *
     * @return Collection<int, WorkspaceMember>
     */
    public function joined(User $user): Collection
    {
        return $this->context->withoutTenancy(fn () => $this->memberships($user)
            ->whereHas('workspace', fn (Builder $workspace) => $workspace->where('owner_id', '<>', $user->id))
            ->get());
    }

    /**
     * @return Builder<WorkspaceMember>
     */
    private function memberships(User $user): Builder
    {
        return WorkspaceMember::query()
            ->select('workspace_members.*')
            ->where('user_id', $user->id)
            ->where('status', '<>', WorkspaceMember::INVITED)
            ->with(['workspace', 'role.permissions'])
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
