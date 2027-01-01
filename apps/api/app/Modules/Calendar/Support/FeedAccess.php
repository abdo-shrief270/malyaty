<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;

/**
 * Who may read the address of a feed. The token only says which feed it is; the right to read is asked again each time, for the member who made it and as
 * GET /calendar asks it. So the feed ends with the membership, the permission or the module.
 */
final class FeedAccess
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly WorkspaceResolver $workspaces,
        private readonly PermissionResolver $permissions,
        private readonly ModuleGate $modules,
    ) {}

    /**
     * Runs the callback as the member. Null when the token opens nothing, whatever the reason.
     *
     * @param  Closure(CalendarFeed, User): string  $read
     */
    public function read(#[\SensitiveParameter] string $token, Closure $read): ?string
    {
        $workspaceId = substr($token, 0, 26);
        $workspace = preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $workspaceId) === 1 ? $this->workspaces->find($workspaceId) : null;
        if ($workspace === null) {
            return null;
        }

        // Takes the workspace, the member and the connection's setting back, however it ends.
        return $this->context->runAs($workspace, function () use ($token, $read): ?string {
            $feed = CalendarFeed::query()->where('token_hash', CalendarFeed::hash($token))->first();
            // A suspended user is not found.
            $user = $feed === null ? null : User::query()->find($feed->user_id);
            $member = $user === null ? null : WorkspaceMember::query()->where('user_id', $user->id)->where('status', WorkspaceMember::ACTIVE)->with('role.permissions')->first();
            if ($feed === null || $user === null || $member === null) {
                return null;
            }
            $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));

            return $this->modules->enabled('calendar') && $this->context->can('calendar.view') ? $read($feed, $user) : null;
        });
    }
}
