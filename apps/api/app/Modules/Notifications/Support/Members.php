<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Runs something as a member of the bound workspace, with what their role holds now. So whatever is told goes through the same
 * scopes and policies as the screens (CLAUDE.md rule 2), and whoever left, is suspended or has no account any more is not told.
 */
final class Members
{
    public function __construct(private readonly WorkspaceContext $context, private readonly PermissionResolver $permissions) {}

    /**
     * @param  Closure(User): void  $callback
     */
    public function each(Closure $callback): void
    {
        foreach ($this->active()->orderBy('id')->get() as $member) {
            $this->act($member, $callback);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(User): T  $callback
     * @return T|null null also when they are no active member any more
     */
    public function actAs(string $userId, Closure $callback): mixed
    {
        $member = $this->active()->where('user_id', $userId)->first();

        return $member === null ? null : $this->act($member, $callback);
    }

    /**
     * @template T
     *
     * @param  Closure(User): T  $callback
     * @return T|null
     */
    private function act(WorkspaceMember $member, Closure $callback): mixed
    {
        $user = $member->user;

        return $user === null ? null : $this->context->runAs($this->context->requireWorkspace(), function () use ($member, $user, $callback) {
            $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));

            return $callback($user);
        });
    }

    /**
     * @return Builder<WorkspaceMember>
     */
    private function active(): Builder
    {
        return WorkspaceMember::query()->where('status', WorkspaceMember::ACTIVE)->with(['user', 'role.permissions']);
    }
}
