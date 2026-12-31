<?php

namespace App\Modules\Tenancy\Testing;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Actions\CreateWorkspace;
use App\Modules\Tenancy\Actions\SaveRole;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;
use Illuminate\Foundation\Testing\TestCase;

/**
 * Test helpers for every module's tests (docs/05-work-packages.md, "Definition of done": tenancy isolation,
 * permission, visibility):
 *
 *     $workspace = Tenants::workspace();                        // with its owner
 *     $viewer = Tenants::member($workspace, Role::VIEWER);
 *     Tenants::as($this, $viewer, $workspace)->postJson('/api/v1/accounts', [...])->assertApiError(403, 'forbidden');
 *     $other = Tenants::workspace();                            // a second workspace cannot read or write
 *     Tenants::within($workspace, fn () => Account::query()->count());
 */
final class Tenants
{
    /**
     * A workspace made the way the product makes one, so it has its owner as a member and everything listeners
     * add to a new workspace.
     *
     * @param  array{type?: string, persona?: string, name?: string, base_currency?: string, country?: string, timezone?: string, locale?: string}  $attributes
     */
    public static function workspace(?User $owner = null, array $attributes = []): Workspace
    {
        return app(CreateWorkspace::class)->handle($owner ?? User::factory()->create(), [
            'type' => 'personal',
            'name' => 'Test workspace',
            ...$attributes,
        ]);
    }

    /** An active member with a system role (by key) or a custom role. */
    public static function member(Workspace $workspace, Role|string $role = Role::MEMBER, ?User $user = null): User
    {
        $user ??= User::factory()->create();

        self::within($workspace, fn () => WorkspaceMember::query()->create([
            'user_id' => $user->id,
            'role_id' => ($role instanceof Role ? $role : Role::system($role))->id,
            'status' => WorkspaceMember::ACTIVE,
            'joined_at' => now(),
        ]));

        return $user;
    }

    /**
     * A custom role of the workspace with these permission keys.
     *
     * @param  list<string>  $permissions
     */
    public static function role(Workspace $workspace, string $name, array $permissions): Role
    {
        return self::within($workspace, fn () => app(SaveRole::class)->handle(null, $name, $permissions), $workspace->owner);
    }

    /** The test client signed in as the user, sending the workspace header. */
    public static function as(TestCase $test, User $user, Workspace|string $workspace): TestCase
    {
        return $test->actingAs($user, 'sanctum')->withHeader(ResolveWorkspace::HEADER, $workspace instanceof Workspace ? $workspace->id : $workspace);
    }

    /**
     * Runs the callback with the workspace bound, as a request or a job would have it. With a user, the callback
     * also acts as that member, so permission checks and the activity log see them.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function within(Workspace $workspace, Closure $callback, ?User $as = null): mixed
    {
        $context = app(WorkspaceContext::class);

        return $context->runAs($workspace, function () use ($context, $callback, $as) {
            if ($as !== null) {
                $role = WorkspaceMember::query()->where('user_id', $as->id)->with('role.permissions')->firstOrFail()->role;
                $context->actingAs($as->id, $role->key, app(PermissionResolver::class)->for($role));
            }

            return $callback();
        });
    }
}
