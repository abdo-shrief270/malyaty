<?php

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The safety net under the application scope (docs/01-architecture.md §2). These tests talk to the tables with raw
// queries, as code that forgot the scope would, and act as a plain database role: row-level security never
// applies to a superuser.
beforeEach(function () {
    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    $this->firstRole = Tenants::role($this->first, 'First role', ['tenancy.view']);
    $this->secondRole = Tenants::role($this->second, 'Second role', ['tenancy.view', 'tenancy.manage']);
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

it('has row-level security forced on every tenant table', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
})->with(['workspace_members', 'roles', 'role_permissions', 'activity_log']);

it('shows a workspace only its own members and activity', function (string $table) {
    expect(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id]);
    });

    expect(DB::table($table)->count())->toBe(0);
})->with(['workspace_members', 'activity_log']);

it('shows a workspace the system roles and its own roles only', function () {
    expect(DB::table('roles')->pluck('key')->sort()->values()->all())->toBe(['admin', 'member', 'owner', 'viewer']);

    $this->context->runAs($this->first, function () {
        expect(DB::table('roles')->where('is_system', false)->pluck('id')->all())->toBe([$this->firstRole->id])
            ->and(DB::table('roles')->count())->toBe(5)
            ->and(DB::table('role_permissions')->pluck('role_id')->unique()->values()->all())->toBe([$this->firstRole->id]);
    });
    $this->context->runAs($this->second, function () {
        expect(DB::table('role_permissions')->where('role_id', $this->firstRole->id)->count())->toBe(0)
            ->and(DB::table('role_permissions')->where('role_id', $this->secondRole->id)->count())->toBe(2);
    });
});

it('refuses raw writes into another workspace', function () {
    $row = fn (string $workspaceId) => [
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $workspaceId, 'role_id' => Role::system(Role::OWNER)->id,
        'status' => 'active', 'user_id' => $this->first->owner_id, 'created_at' => now(), 'updated_at' => now(),
    ];

    $this->context->runAs($this->first, function () use ($row) {
        // Making yourself the owner of somebody else's workspace.
        expect(fn () => DB::transaction(fn () => DB::table('workspace_members')->insert($row($this->second->id))))->toThrow(QueryException::class)
            ->and(DB::table('workspace_members')->where('workspace_id', $this->second->id)->update(['status' => 'suspended']))->toBe(0)
            ->and(DB::table('workspace_members')->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(DB::table('activity_log')->where('workspace_id', $this->second->id)->delete())->toBe(0)
            // Moving your own row into the other workspace.
            ->and(fn () => DB::transaction(fn () => DB::table('workspace_members')->update(['workspace_id' => $this->second->id])))->toThrow(QueryException::class);
    });

    $this->context->runAs($this->second, fn () => expect(DB::table('workspace_members')->where('status', 'active')->count())->toBe(1));
});

it('refuses raw writes to system roles and to the roles of another workspace', function () {
    $permission = fn (string $roleId) => ['id' => Str::lower((string) Str::ulid()), 'role_id' => $roleId, 'permission' => 'tenancy.manage', 'created_at' => now(), 'updated_at' => now()];

    $this->context->runAs($this->first, function () use ($permission) {
        $admin = DB::table('roles')->where('key', 'admin')->whereNull('workspace_id')->value('id');

        expect(DB::table('roles')->whereNull('workspace_id')->update(['name' => 'Hacked']))->toBe(0)
            ->and(DB::table('roles')->whereNull('workspace_id')->delete())->toBe(0)
            ->and(DB::table('role_permissions')->where('role_id', $admin)->delete())->toBe(0)
            ->and(DB::table('roles')->where('id', $this->secondRole->id)->update(['name' => 'Hacked']))->toBe(0)
            ->and(DB::table('roles')->where('id', $this->secondRole->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('roles')->insert([
                'id' => Str::lower((string) Str::ulid()), 'workspace_id' => null, 'key' => 'root', 'name' => 'Root', 'is_system' => true, 'created_at' => now(), 'updated_at' => now(),
            ])))->toThrow(QueryException::class)
            // Granting a key to a system role or to another workspace's role.
            ->and(fn () => DB::transaction(fn () => DB::table('role_permissions')->insert($permission($admin))))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => DB::table('role_permissions')->insert($permission($this->secondRole->id))))->toThrow(QueryException::class)
            ->and(DB::table('role_permissions')->where('role_id', $this->secondRole->id)->delete())->toBe(0);

        // Its own role is writable.
        DB::table('role_permissions')->insert($permission($this->firstRole->id));
    });

    expect(DB::table('roles')->where('name', 'Hacked')->count())->toBe(0)
        ->and(DB::table('roles')->whereNull('workspace_id')->count())->toBe(4);
});

it('lets the platform cross workspaces only while tenancy is switched off', function () {
    $count = $this->context->withoutTenancy(fn () => DB::table('workspace_members')->count());

    expect($count)->toBe(2)->and(DB::table('workspace_members')->count())->toBe(0);
});
