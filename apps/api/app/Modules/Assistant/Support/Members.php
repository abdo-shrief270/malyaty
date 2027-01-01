<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;
use Illuminate\Auth\RequestGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Lets a job act as the member who asked, with what their role holds now and not when they asked. */
final class Members
{
    public function __construct(private readonly WorkspaceContext $context, private readonly PermissionResolver $permissions) {}

    /**
     * With the workspace bound.
     *
     * @param  Closure(User): void  $callback
     * @return bool false when they are no active member any more
     */
    public function actAs(string $userId, Closure $callback): bool
    {
        $member = $this->active($userId)->with('role.permissions')->first();
        $user = User::query()->find($userId);
        if ($member === null || $user === null) {
            return false;
        }

        $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));
        $guard = Auth::guard('sanctum');
        try {
            $callback($user);
        } finally {
            // The worker's next job is somebody else's.
            if ($guard instanceof RequestGuard) {
                $guard->forgetUser();
            }
        }

        return true;
    }

    /** Whether they are still one, for a job that took a while. */
    public function isActive(string $userId): bool
    {
        return $this->active($userId)->exists();
    }

    /** @return Builder<WorkspaceMember> */
    private function active(string $userId): Builder
    {
        return WorkspaceMember::query()->where('user_id', $userId)->where('status', WorkspaceMember::ACTIVE);
    }

    /** The bound workspace, as it is now. */
    public function workspace(): Workspace
    {
        return Workspace::query()->findOrFail($this->context->requireId());
    }
}
