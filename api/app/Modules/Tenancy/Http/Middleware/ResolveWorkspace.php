<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `workspace` (docs/01-architecture.md §2): reads `X-Workspace-Id`, checks that the signed-in
 * user is an active member, and binds the workspace with the member's permissions for the request. Missing header,
 * unknown workspace, not a member, invited or suspended: all answer `403 workspace_forbidden`, so the answer does
 * not say which workspaces exist. The binding, and with it the row-level security setting on the connection, is
 * dropped when the request is done.
 */
final class ResolveWorkspace
{
    public const string HEADER = 'X-Workspace-Id';

    public function __construct(private readonly WorkspaceContext $context, private readonly PermissionResolver $permissions) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $workspaceId = $request->headers->get(self::HEADER);

        $member = $user instanceof User && is_string($workspaceId) && preg_match('/^[0-9a-z]{26}$/', $workspaceId) === 1
            ? $this->membership($user, $workspaceId)
            : null;

        if (! $user instanceof User || $member === null) {
            throw ApiException::forbidden('workspace_forbidden');
        }

        $this->context->bind($member->workspace);
        $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));
        $request->attributes->set('tenancy.member', $member);

        if ($user->last_workspace_id !== $member->workspace_id) {
            $user->forceFill(['last_workspace_id' => $member->workspace_id])->saveQuietly();
        }

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }

    /** The one place a membership is read before its workspace is bound. */
    private function membership(User $user, string $workspaceId): ?WorkspaceMember
    {
        return $this->context->withoutTenancy(
            fn () => WorkspaceMember::query()
                ->where('workspace_id', $workspaceId)
                ->where('user_id', $user->id)
                ->where('status', WorkspaceMember::ACTIVE)
                ->whereHas('workspace')
                ->with(['workspace', 'role.permissions'])
                ->first(),
        );
    }
}
