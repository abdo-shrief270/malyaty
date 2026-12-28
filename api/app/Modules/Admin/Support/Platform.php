<?php

namespace App\Modules\Admin\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Closure;

/**
 * How the admin endpoints reach tenant data (CLAUDE.md rule 1). Work on one workspace runs inside it, with the
 * workspace scope and row-level security on, exactly as a request of that workspace would. Only the reads that span
 * workspaces switch tenancy off, through the Kernel's `withoutTenancy`, and nothing is written there.
 */
final class Platform
{
    /** What the acting admin is called in the workspace. For display: it carries no permission key. */
    public const string ROLE = 'super_admin';

    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * Runs the callback inside the workspace. With an admin, the workspace's activity log and `enabled_by` name
     * them as the actor.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(Workspace $workspace, ?User $admin, Closure $callback): mixed
    {
        return $this->context->runAs($workspace, function () use ($admin, $callback) {
            if ($admin !== null) {
                $this->context->actingAs($admin->id, self::ROLE, []);
            }

            return $callback();
        });
    }

    /**
     * A read across every workspace.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function across(Closure $callback): mixed
    {
        return $this->context->withoutTenancy($callback);
    }
}
