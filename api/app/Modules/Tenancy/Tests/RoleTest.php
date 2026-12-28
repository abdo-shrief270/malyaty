<?php

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\RolePermission;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Tenancy\Testing\Tenants;

/** This module, what it requires, and the Kernel's fixture module, which is a feature module with an owner-only key. */
function resolverWithFeatureModule(): PermissionResolver
{
    $fixtures = ModuleRegistry::discover(
        dirname(__DIR__, 2).'/Kernel/Tests/Fixtures/Modules',
        'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules',
    );

    $modules = app(ModuleRegistry::class);

    return new PermissionResolver(new ModuleRegistry([$modules->get('auth'), $modules->get('tenancy'), ...array_values($fixtures->all())]));
}

/**
 * Only this module's keys, so the tests do not change with every module that is added.
 *
 * @param  list<string>  $permissions
 * @return list<string>
 */
function tenancyKeys(array $permissions): array
{
    return array_values(array_filter($permissions, fn (string $key) => str_starts_with($key, 'tenancy.')));
}

it('derives what the system roles may do from the modules that exist', function () {
    $resolver = resolverWithFeatureModule();

    expect($resolver->for(Role::system(Role::OWNER)))->toEqualCanonicalizing([
        'tenancy.view', 'tenancy.manage', 'tenancy.delete', 'kernel_notes.view', 'kernel_notes.create', 'kernel_notes.manage',
    ])->and($resolver->for(Role::system(Role::ADMIN)))->toEqualCanonicalizing([
        // Everything except the owner-only keys.
        'tenancy.view', 'tenancy.manage', 'kernel_notes.view', 'kernel_notes.create',
    ])->and($resolver->for(Role::system(Role::MEMBER)))->toEqualCanonicalizing([
        // Reads everywhere, writes in the feature modules, no settings.
        'tenancy.view', 'kernel_notes.view', 'kernel_notes.create',
    ])->and($resolver->for(Role::system(Role::VIEWER)))->toEqualCanonicalizing([
        'tenancy.view', 'kernel_notes.view',
    ]);
});

it('gives a custom role its stored keys, without owner-only keys and keys of modules that are gone', function () {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Bookkeeper', ['tenancy.view']);
    Tenants::within($workspace, function () use ($role) {
        foreach (['kernel_notes.create', 'kernel_notes.manage', 'removed_module.view', 'tenancy.delete'] as $key) {
            $role->permissions()->create(['permission' => $key]);
        }
    });

    $role = Tenants::within($workspace, fn () => Role::query()->with('permissions')->findOrFail($role->id));

    expect(resolverWithFeatureModule()->for($role))->toEqualCanonicalizing(['tenancy.view', 'kernel_notes.create'])
        ->and(app(PermissionResolver::class)->for($role))->toBe(['tenancy.view']);
});

it('lists the system roles first, then the workspace\'s own', function () {
    $workspace = Tenants::workspace();
    Tenants::role($workspace, 'Zed', ['tenancy.view']);
    Tenants::role($workspace, 'accountant', []);
    Tenants::role(Tenants::workspace(), 'Elsewhere', ['tenancy.view']);
    $viewer = Tenants::member($workspace, Role::VIEWER);

    $response = Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/roles')->assertOk()->assertContract();

    expect($response->json('data.*.key'))->toBe(['owner', 'admin', 'member', 'viewer', 'accountant', 'zed'])
        ->and(tenancyKeys($response->json('data.0.permissions')))->toBe(['tenancy.view', 'tenancy.manage', 'tenancy.delete'])
        ->and(tenancyKeys($response->json('data.1.permissions')))->toBe(['tenancy.view', 'tenancy.manage'])
        ->and(tenancyKeys($response->json('data.3.permissions')))->toBe(['tenancy.view'])
        ->and($response->json('data.4.is_system'))->toBeFalse();
    expect($this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/roles')->json('data.*.name'))
        ->toBe(['المالك', 'مدير', 'عضو', 'مشاهد', 'accountant', 'Zed']);
});

it('lists every permission key for the role editor', function () {
    $workspace = Tenants::workspace();

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/permissions')->assertOk()->assertContract();

    expect(array_values(array_filter($response->json('data'), fn (array $row) => $row['module'] === 'tenancy')))->toBe([
        ['key' => 'tenancy.view', 'module' => 'tenancy', 'action' => 'view', 'owner_only' => false],
        ['key' => 'tenancy.manage', 'module' => 'tenancy', 'action' => 'manage', 'owner_only' => false],
        ['key' => 'tenancy.delete', 'module' => 'tenancy', 'action' => 'delete', 'owner_only' => true],
    ])->and(array_column($response->json('data'), 'key'))->toBe(array_keys(app(ModuleRegistry::class)->permissions()));
});

it('creates, changes and deletes a custom role', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $created = $client->postJson('/api/v1/roles', ['name' => 'Book Keeper', 'permissions' => ['tenancy.view', 'tenancy.manage', 'tenancy.view']])
        ->assertCreated()->assertContract();
    $created->assertJsonPath('data.key', 'book_keeper')->assertJsonPath('data.name', 'Book Keeper')->assertJsonPath('data.is_system', false);
    expect($created->json('data.permissions'))->toEqualCanonicalizing(['tenancy.view', 'tenancy.manage']);
    $id = $created->json('data.id');

    // A second role with the same name gets its own key.
    $client->postJson('/api/v1/roles', ['name' => 'Book Keeper', 'permissions' => []])->assertCreated()->assertJsonPath('data.key', 'book_keeper_2');
    // A name with nothing to make a key from, and the name of a system role, work too.
    $client->postJson('/api/v1/roles', ['name' => 'مراجع', 'permissions' => []])->assertCreated()->assertJsonPath('data.name', 'مراجع');
    $client->postJson('/api/v1/roles', ['name' => 'Owner', 'permissions' => []])->assertCreated()->assertJsonPath('data.key', 'owner_2')->assertJsonPath('data.permissions', []);

    $client->getJson("/api/v1/roles/{$id}")->assertOk()->assertContract()->assertJsonPath('data.key', 'book_keeper');
    $client->patchJson("/api/v1/roles/{$id}", ['permissions' => ['tenancy.view']])
        ->assertOk()->assertContract()->assertJsonPath('data.permissions', ['tenancy.view'])->assertJsonPath('data.name', 'Book Keeper');
    // The key stays when the name changes: members and logs point at it.
    $client->patchJson("/api/v1/roles/{$id}", ['name' => 'Accountant'])
        ->assertOk()->assertJsonPath('data.name', 'Accountant')->assertJsonPath('data.key', 'book_keeper')->assertJsonPath('data.permissions', ['tenancy.view']);

    $client->deleteJson("/api/v1/roles/{$id}")->assertNoContent()->assertContract();
    $client->getJson("/api/v1/roles/{$id}")->assertApiError(404, 'not_found')->assertContract();

    $actions = Tenants::within($workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->pluck('action')->all());
    expect($actions)->toBe(['role.created', 'role.updated', 'role.updated', 'role.deleted'])
        ->and(RolePermission::query()->where('role_id', $id)->count())->toBe(0);
});

it('takes effect for the members who hold the role', function () {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Helper', ['tenancy.view']);
    $helper = Tenants::member($workspace, $role);

    Tenants::as($this, $helper, $workspace)->getJson('/api/v1/activity')->assertApiError(403, 'forbidden');

    Tenants::as($this, $workspace->owner, $workspace)->patchJson("/api/v1/roles/{$role->id}", ['permissions' => ['tenancy.view', 'tenancy.manage']])->assertOk();

    Tenants::as($this, $helper, $workspace)->getJson('/api/v1/activity')->assertOk();
});

it('refuses a role that cannot be', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->postJson('/api/v1/roles', [])->assertValidationFailed(['name', 'permissions'])->assertContract();
    $client->postJson('/api/v1/roles', ['name' => 'X', 'permissions' => 'all'])->assertValidationFailed(['permissions'])->assertContract();
    // Unknown keys and owner-only keys cannot be given.
    $client->postJson('/api/v1/roles', ['name' => 'X', 'permissions' => ['accounts.fly']])->assertValidationFailed(['permissions'])->assertContract();
    $client->postJson('/api/v1/roles', ['name' => 'X', 'permissions' => ['tenancy.delete']])->assertValidationFailed(['permissions']);

    expect(Tenants::within($workspace, fn () => Role::query()->where('is_system', false)->count()))->toBe(0);
});

it('keeps the system roles as they are', function () {
    $workspace = Tenants::workspace();
    $admin = Role::system(Role::ADMIN);
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->patchJson("/api/v1/roles/{$admin->id}", ['name' => 'Boss', 'permissions' => []])->assertApiError(422, 'system_role_is_fixed')->assertContract();
    $client->deleteJson("/api/v1/roles/{$admin->id}")->assertApiError(422, 'system_role_is_fixed')->assertContract();

    expect($admin->refresh()->name)->toBe('Admin');
});

it('does not delete a role somebody still holds', function () {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Helper', ['tenancy.view']);
    Tenants::member($workspace, $role);

    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/roles/{$role->id}")->assertApiError(409, 'role_in_use')->assertContract();

    expect(Tenants::within($workspace, fn () => WorkspaceMember::query()->where('role_id', $role->id)->count()))->toBe(1);
});

it('lets only those who manage the workspace edit roles', function (string $roleKey) {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Helper', ['tenancy.view']);
    $user = Tenants::member($workspace, $roleKey);
    $client = Tenants::as($this, $user, $workspace);

    $client->getJson('/api/v1/roles')->assertOk();
    $client->getJson('/api/v1/permissions')->assertOk();
    $client->postJson('/api/v1/roles', ['name' => 'Mine', 'permissions' => ['tenancy.manage']])->assertApiError(403, 'forbidden')->assertContract();
    $client->patchJson("/api/v1/roles/{$role->id}", ['permissions' => ['tenancy.manage']])->assertApiError(403, 'forbidden')->assertContract();
    $client->deleteJson("/api/v1/roles/{$role->id}")->assertApiError(403, 'forbidden')->assertContract();

    expect(app(PermissionResolver::class)->for(Tenants::within($workspace, fn () => Role::query()->with('permissions')->findOrFail($role->id))))->toBe(['tenancy.view']);
})->with([Role::MEMBER, Role::VIEWER]);

it('cannot see, change, delete or assign a role of another workspace', function () {
    $workspace = Tenants::workspace();
    $other = Tenants::workspace();
    $theirs = Tenants::role($other, 'Theirs', ['tenancy.view']);
    $member = Tenants::member($workspace);
    $memberRow = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->sole());
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->getJson("/api/v1/roles/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    $client->patchJson("/api/v1/roles/{$theirs->id}", ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    $client->deleteJson("/api/v1/roles/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    $client->patchJson("/api/v1/members/{$memberRow->id}", ['role_id' => $theirs->id])->assertValidationFailed(['role_id'])->assertContract();
    expect($client->getJson('/api/v1/roles')->json('data.*.key'))->not->toContain('theirs');

    expect(Tenants::within($other, fn () => Role::query()->findOrFail($theirs->id))->name)->toBe('Theirs');
});

describe('nobody hands out more than they hold', function () {
    beforeEach(function () {
        $this->workspace = Tenants::workspace();
        // Manages members and roles, and nothing else.
        $this->managerRole = Tenants::role($this->workspace, 'People manager', ['tenancy.view', 'tenancy.manage']);
        $this->manager = Tenants::member($this->workspace, $this->managerRole);
        $this->client = fn () => Tenants::as($this, $this->manager, $this->workspace);
    });

    it('cannot widen the role it holds itself', function () {
        ($this->client)()->patchJson("/api/v1/roles/{$this->managerRole->id}", ['permissions' => ['tenancy.view', 'tenancy.manage', 'entitlements.manage']])
            ->assertApiError(422, 'cannot_change_self')->assertContract();
        ($this->client)()->patchJson("/api/v1/roles/{$this->managerRole->id}", ['name' => 'Boss'])->assertApiError(422, 'cannot_change_self');

        ($this->client)()->patchJson('/api/v1/modules/anything', ['enabled' => true])->assertApiError(403, 'forbidden');
        Tenants::within($this->workspace, fn () => expect($this->managerRole->refresh()->permissions()->pluck('permission')->sort()->values()->all())->toBe(['tenancy.manage', 'tenancy.view']));
    });

    it('cannot make or change a role with keys it lacks', function () {
        ($this->client)()->postJson('/api/v1/roles', ['name' => 'Shadow admin', 'permissions' => ['tenancy.view', 'entitlements.manage', 'entitlements.view']])
            ->assertApiError(403, 'cannot_grant_more')->assertContract()
            ->assertJsonPath('error.details.permissions', ['entitlements.manage', 'entitlements.view']);

        // A role within its own keys is fine, and stays fine to change.
        $id = ($this->client)()->postJson('/api/v1/roles', ['name' => 'Reader', 'permissions' => ['tenancy.view']])->assertCreated()->json('data.id');
        ($this->client)()->patchJson("/api/v1/roles/{$id}", ['permissions' => ['tenancy.view', 'entitlements.view']])->assertApiError(403, 'cannot_grant_more');
        ($this->client)()->patchJson("/api/v1/roles/{$id}", ['name' => 'Readers'])->assertOk();

        // A role that holds more than the manager is not theirs to strip or delete.
        $strong = Tenants::role($this->workspace, 'Features', ['tenancy.view', 'entitlements.manage']);
        ($this->client)()->patchJson("/api/v1/roles/{$strong->id}", ['permissions' => []])->assertApiError(403, 'cannot_grant_more');
        ($this->client)()->deleteJson("/api/v1/roles/{$strong->id}")->assertApiError(403, 'cannot_grant_more')->assertContract();
        Tenants::within($this->workspace, fn () => expect(Role::query()->whereKey($strong->id)->exists())->toBeTrue());
    });

    it('cannot give, invite with, or take away a role that holds more', function () {
        $admin = Role::system(Role::ADMIN);
        $reader = Tenants::role($this->workspace, 'Reader', ['tenancy.view']);
        $someone = Tenants::member($this->workspace, $reader);
        $anAdmin = Tenants::member($this->workspace, Role::ADMIN);
        $memberId = fn (User $user) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $user->id)->sole()->id);

        ($this->client)()->patchJson('/api/v1/members/'.$memberId($someone), ['role_id' => $admin->id])
            ->assertApiError(403, 'cannot_grant_more')->assertContract();
        ($this->client)()->postJson('/api/v1/members/invite', ['email' => 'friend@example.com', 'role_id' => $admin->id])
            ->assertApiError(403, 'cannot_grant_more')->assertContract();
        ($this->client)()->patchJson('/api/v1/members/'.$memberId($anAdmin), ['status' => 'suspended'])->assertApiError(403, 'cannot_grant_more');
        ($this->client)()->patchJson('/api/v1/members/'.$memberId($anAdmin), ['role_id' => $reader->id])->assertApiError(403, 'cannot_grant_more');
        ($this->client)()->deleteJson('/api/v1/members/'.$memberId($anAdmin))->assertApiError(403, 'cannot_grant_more')->assertContract();

        Tenants::within($this->workspace, function () use ($someone, $anAdmin) {
            expect(WorkspaceMember::query()->where('user_id', $someone->id)->sole()->role->key)->toBe('reader')
                ->and(WorkspaceMember::query()->where('user_id', $anAdmin->id)->sole()->status)->toBe('active')
                ->and(WorkspaceMember::query()->where('invited_email', 'friend@example.com')->exists())->toBeFalse();
        });

        // Within its own keys it manages members as before.
        ($this->client)()->postJson('/api/v1/members/invite', ['email' => 'friend@example.com', 'role_id' => $reader->id])->assertCreated();
        ($this->client)()->patchJson('/api/v1/members/'.$memberId($someone), ['status' => 'suspended'])->assertOk();
        ($this->client)()->deleteJson('/api/v1/members/'.$memberId($someone))->assertNoContent();
    });

    it('leaves admins and the owner what they could do before', function () {
        $admin = Tenants::member($this->workspace, Role::ADMIN);
        $other = Tenants::member($this->workspace, Role::ADMIN);
        $otherId = Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $other->id)->sole()->id);

        Tenants::as($this, $admin, $this->workspace)->patchJson("/api/v1/roles/{$this->managerRole->id}", ['permissions' => ['tenancy.view']])->assertOk();
        Tenants::as($this, $admin, $this->workspace)->patchJson("/api/v1/members/{$otherId}", ['role_id' => Role::system(Role::VIEWER)->id])->assertOk();
        // Still nobody but the owner makes an owner.
        Tenants::as($this, $admin, $this->workspace)->patchJson("/api/v1/members/{$otherId}", ['role_id' => Role::system(Role::OWNER)->id])->assertApiError(403, 'forbidden');
        Tenants::as($this, $this->workspace->owner, $this->workspace)->patchJson("/api/v1/members/{$otherId}", ['role_id' => Role::system(Role::ADMIN)->id])->assertOk();
    });
});
