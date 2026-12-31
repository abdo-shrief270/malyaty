<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => registerAdminFixtureModules());

function workspaceIds(TestResponse $response): array
{
    return array_column($response->assertOk()->json('data'), 'id');
}

function newPlan(string $key, array $modules = ['*'], array $limits = [], string $name = ''): Plan
{
    return Plan::query()->create(['key' => $key, 'name' => $name ?: ucfirst($key), 'modules' => $modules, 'limits' => $limits]);
}

it('lists every workspace with its owner, plan and member count', function () {
    asSuperAdmin();
    $studio = Tenants::workspace(User::factory()->create(['name' => 'Laila']), ['name' => 'Nile Studio', 'type' => 'business', 'base_currency' => 'EGP']);
    Tenants::member($studio, 'admin');
    Tenants::member($studio, 'viewer');
    $pro = Features::plan($studio);
    $this->travel(1)->minutes();
    $home = Tenants::workspace(null, ['name' => 'Home']);
    $free = Plan::query()->where('is_default', true)->firstOrFail();

    $response = panel()->getJson('/api/v1/admin/workspaces')->assertOk()->assertContract();

    expect(array_column($response->json('data'), 'id'))->toBe([$home->id, $studio->id]);
    expect($response->json('data.1'))->toMatchArray([
        'id' => $studio->id, 'name' => 'Nile Studio', 'type' => 'business', 'base_currency' => 'EGP',
        'owner' => ['id' => $studio->owner_id, 'name' => 'Laila', 'email' => $studio->owner->email],
        'plan' => ['id' => $pro->id, 'key' => $pro->key, 'name' => 'Test plan'],
        'members_count' => 3, 'closed' => false, 'closed_at' => null,
    ]);
    expect($response->json('data.0'))->toMatchArray(['members_count' => 1, 'plan' => ['id' => $free->id, 'key' => 'free', 'name' => $free->name]])
        ->and($response->json('data.0'))->not->toHaveKeys(['members', 'usage', 'modules'])
        ->and($response->json('meta'))->toBe(['next_cursor' => null]);
});

it('pages through the workspaces with a cursor', function () {
    asSuperAdmin();
    foreach (range(1, 5) as $i) {
        Tenants::workspace(null, ['name' => 'Workspace '.$i]);
        $this->travel(1)->seconds();
    }

    $first = panel()->getJson('/api/v1/admin/workspaces?limit=2')->assertOk()->assertContract();
    $second = panel()->getJson('/api/v1/admin/workspaces?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk()->assertContract();
    $third = panel()->getJson('/api/v1/admin/workspaces?limit=2&cursor='.$second->json('meta.next_cursor'))->assertOk();

    expect(array_column([...$first->json('data'), ...$second->json('data'), ...$third->json('data')], 'name'))
        ->toBe(['Workspace 5', 'Workspace 4', 'Workspace 3', 'Workspace 2', 'Workspace 1'])
        ->and($third->json('meta.next_cursor'))->toBeNull();
});

it('searches and filters the workspaces', function () {
    asSuperAdmin();
    $laila = User::factory()->create(['name' => 'Laila Hassan', 'email' => 'laila@studio.example']);
    $studio = Tenants::workspace($laila, ['name' => 'Nile Studio', 'type' => 'business']);
    $home = Tenants::workspace($laila, ['name' => 'Home']);
    $shop = Tenants::workspace(null, ['name' => 'Corner shop', 'type' => 'business']);
    $guest = Tenants::member($shop, 'member');
    $closed = Tenants::workspace(null, ['name' => 'Closed studio']);
    $closed->delete();
    $pro = Features::plan($shop);
    $free = Plan::query()->where('is_default', true)->firstOrFail();

    $ids = fn (string $query): array => collect(workspaceIds(panel()->getJson('/api/v1/admin/workspaces?'.$query)->assertContract()))->sort()->values()->all();
    $sorted = fn (Workspace ...$workspaces): array => collect($workspaces)->pluck('id')->sort()->values()->all();

    expect($ids('search=STUDIO'))->toBe($sorted($studio, $home, $closed))   // by name, and by the owner's email
        ->and($ids('search=corner'))->toBe($sorted($shop))
        ->and($ids('search=hassan'))->toBe($sorted($studio, $home))
        ->and($ids('search=nothing-like-this'))->toBe([])
        ->and($ids('filter[type]=business'))->toBe($sorted($studio, $shop))
        ->and($ids('filter[type]=personal&filter[closed]=false'))->toBe($sorted($home))
        ->and($ids('filter[closed]=true'))->toBe($sorted($closed))
        ->and($ids('filter[plan_id]='.$pro->id))->toBe($sorted($shop))
        ->and($ids('filter[plan_id]='.$free->id.'&filter[closed]=0'))->toBe($sorted($studio, $home))
        ->and($ids('filter[owner_id]='.$laila->id))->toBe($sorted($studio, $home))
        ->and($ids('filter[member_id]='.$guest->id))->toBe($sorted($shop))
        ->and($ids('filter[member_id]='.$laila->id.'&filter[type]=business'))->toBe($sorted($studio));

    expect(workspaceIds(panel()->getJson('/api/v1/admin/workspaces?sort=name&filter[closed]=false')))->toBe([$shop->id, $home->id, $studio->id])
        ->and(workspaceIds(panel()->getJson('/api/v1/admin/workspaces?sort=-name&filter[closed]=false')))->toBe([$studio->id, $home->id, $shop->id]);

    $row = panel()->getJson('/api/v1/admin/workspaces?filter[closed]=true')->json('data.0');
    expect($row['closed'])->toBeTrue()->and($row['closed_at'])->not->toBeNull();

    panel()->getJson('/api/v1/admin/workspaces?filter[type]=family')->assertValidationFailed(['filter.type'])->assertContract();
    panel()->getJson('/api/v1/admin/workspaces?filter[closed]=perhaps')->assertValidationFailed(['filter.closed']);
    panel()->getJson('/api/v1/admin/workspaces?sort=owner')->assertValidationFailed(['sort']);
    panel()->getJson('/api/v1/admin/workspaces?limit=0')->assertValidationFailed(['limit']);
});

it('shows one workspace: owner, members and roles, plan, usage of every metric and module states', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Nile Studio']);
    $viewer = Tenants::member($workspace, 'viewer');
    $role = Tenants::role($workspace, 'Bookkeeper', ['fx_ledger.view']);
    $bookkeeper = Tenants::member($workspace, $role);
    $plan = Features::plan($workspace, ['fx_ledger', 'fx_projects'], ['ai_credits' => 100, 'members' => 5]);
    Features::enable($workspace, 'fx_ledger');
    // A period is one of the workspace's own calendar, which is ahead of UTC in the evening.
    Tenants::within($workspace, function () {
        UsageCounter::query()->create(['metric' => 'ai_credits', 'period' => now('Africa/Cairo')->format('Y-m'), 'value' => 40]);
        UsageCounter::query()->create(['metric' => 'api_requests', 'period' => now('Africa/Cairo')->format('Y-m-d'), 'value' => 7]);
    });
    $admin = asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray([
        'id' => $workspace->id, 'name' => 'Nile Studio', 'type' => 'personal', 'members_count' => 3, 'closed' => false,
        'owner' => ['id' => $workspace->owner_id, 'name' => $workspace->owner->name, 'email' => $workspace->owner->email],
        'plan' => ['id' => $plan->id, 'key' => $plan->key, 'name' => 'Test plan'],
    ]);

    $members = collect($response->json('data.members'))->keyBy('user.id');
    expect($members)->toHaveCount(3)
        ->and($members[$workspace->owner_id]['role'])->toMatchArray(['key' => 'owner', 'is_system' => true])
        ->and($members[$viewer->id]['role']['key'])->toBe('viewer')
        ->and($members[$viewer->id]['status'])->toBe('active')
        ->and($members[$bookkeeper->id]['role'])->toMatchArray(['id' => $role->id, 'name' => 'Bookkeeper', 'is_system' => false])
        ->and($members[$bookkeeper->id]['user'])->toBe(['id' => $bookkeeper->id, 'name' => $bookkeeper->name, 'email' => $bookkeeper->email]);

    $usage = collect($response->json('data.usage'))->keyBy('metric');
    expect($usage->keys()->sort()->values()->all())->toBe(['ai_credits', 'api_requests', 'members', 'storage_bytes', 'webhook_events'])
        ->and($usage['ai_credits'])->toMatchArray(['used' => 40, 'limit' => 100, 'period' => now('Africa/Cairo')->format('Y-m')])
        ->and($usage['members'])->toMatchArray(['used' => 3, 'limit' => 5, 'period' => null, 'resets_on' => null])
        // Not in the plan: not limited, counted all the same.
        ->and($usage['api_requests'])->toMatchArray(['used' => 7, 'limit' => null, 'period' => now('Africa/Cairo')->format('Y-m-d')])
        ->and($usage['storage_bytes'])->toMatchArray(['used' => 0, 'limit' => null, 'period' => null, 'resets_on' => null])
        ->and($usage['webhook_events'])->toMatchArray(['used' => 0, 'limit' => null]);

    $modules = collect($response->json('data.modules'))->keyBy('key');
    expect($modules['fx_home'])->toMatchArray(['core' => true, 'state' => 'enabled', 'reason' => null, 'switched_on' => true, 'enabled_via' => null])
        ->and($modules['fx_ledger'])->toMatchArray(['core' => false, 'state' => 'enabled', 'switched_on' => true, 'enabled_via' => 'manual', 'enabled_by' => $workspace->owner_id, 'required_by' => []])
        ->and($modules['fx_ledger']['enabled_at'])->not->toBeNull()
        ->and($modules['fx_projects'])->toMatchArray(['state' => 'available', 'reason' => null, 'switched_on' => false, 'requires' => ['fx_ledger'], 'enabled_via' => null, 'enabled_by' => null, 'enabled_at' => null])
        ->and($modules['fx_custody'])->toMatchArray(['state' => 'unavailable', 'reason' => 'workspace_type', 'workspace_types' => ['business']]);

    // Reading writes nothing.
    expect(AdminAuditLog::query()->where('admin_id', $admin->id)->count())->toBe(0);
});

it('shows a closed workspace, a suspended owner and a pending invitation as they are', function () {
    $workspace = Tenants::workspace();
    Tenants::within($workspace, fn () => WorkspaceMember::query()->create([
        'invited_email' => 'new@example.com', 'role_id' => Role::system('member')->id, 'status' => WorkspaceMember::INVITED,
        'invite_token' => hash('sha256', 'secret-invite-token'), 'invite_expires_at' => now()->addWeek(),
    ]));
    $workspace->owner->delete();
    $workspace->delete();
    asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk()->assertContract();

    expect($response->json('data.closed'))->toBeTrue()
        ->and($response->json('data.owner.id'))->toBe($workspace->owner_id)
        ->and($response->json('data.members_count'))->toBe(1);
    $invited = collect($response->json('data.members'))->firstWhere('status', 'invited');
    expect($invited)->toMatchArray(['user' => null, 'invited_email' => 'new@example.com', 'joined_at' => null]);
    expect($response->getContent())->not->toContain('invite_token')->not->toContain(hash('sha256', 'secret-invite-token'));

    panel()->getJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0')->assertApiError(404, 'not_found')->assertContract();
});

it('changes the plan of a workspace, at once for its members', function () {
    $workspace = Tenants::workspace();
    $owner = $workspace->owner;
    Features::enable($workspace, 'fx_ledger');
    $starter = newPlan('starter', ['fx_projects'], ['ai_credits' => 10]);
    $pro = newPlan('pro', ['*'], ['ai_credits' => 500, 'members' => 20]);
    $admin = asSuperAdmin();

    expect(capabilitiesOf($workspace)['modules']['fx_ledger']['state'])->toBe('enabled');

    $response = panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => $starter->id])->assertOk()->assertContract();

    expect($response->json('meta.changed'))->toBeTrue()
        ->and($response->json('data.plan'))->toBe(['id' => $starter->id, 'key' => 'starter', 'name' => 'Starter'])
        ->and(collect($response->json('data.modules'))->firstWhere('key', 'fx_ledger'))->toMatchArray(['state' => 'unavailable', 'reason' => 'plan', 'switched_on' => true])
        ->and(collect($response->json('data.usage'))->firstWhere('metric', 'ai_credits')['limit'])->toBe(10);

    // The member's very next request sees the new plan.
    $capabilities = capabilitiesOf($workspace);
    expect($capabilities['modules']['fx_ledger'])->toBe(['state' => 'unavailable', 'reason' => 'plan'])
        ->and($capabilities['limits']['ai_credits']['limit'])->toBe(10)
        ->and($capabilities['limits'])->not->toHaveKey('members');

    $audit = lastAudit('workspace.plan_changed');
    expect($audit->admin_id)->toBe($admin->id)
        ->and($audit->subject_type)->toBe('workspace')
        ->and($audit->subject_id)->toBe($workspace->id)
        ->and($audit->subject_label)->toBe($workspace->name)
        ->and($audit->changes)->toEqual(['plan' => ['old' => 'free', 'new' => 'starter']]);
    // The workspace's own log has it too, with the admin as the actor.
    expect(activityOf($workspace))->toContain(['subscription.started', $admin->id]);

    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => $pro->id])->assertOk()->assertJsonPath('meta.changed', true);
    $capabilities = capabilitiesOf($workspace, $owner);
    expect($capabilities['modules']['fx_ledger']['state'])->toBe('enabled')
        ->and($capabilities['limits']['ai_credits']['limit'])->toBe(500)
        ->and($capabilities['limits']['members']['limit'])->toBe(20);

    // The same plan again changes nothing and writes nothing.
    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => $pro->id])->assertOk()->assertContract()->assertJsonPath('meta.changed', false);
    expect(AdminAuditLog::query()->where('action', 'workspace.plan_changed')->count())->toBe(2);
});

it('refuses a plan change it cannot make', function () {
    $workspace = Tenants::workspace();
    asSuperAdmin();

    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan")->assertValidationFailed(['plan_id'])->assertContract();
    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => '01jabcdefghjkmnpqrstvwxyz0'])->assertValidationFailed(['plan_id']);
    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => ['free']])->assertValidationFailed(['plan_id']);
    panel()->putJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0/plan', ['plan_id' => Plan::query()->firstOrFail()->id])->assertApiError(404, 'not_found');

    expect(AdminAuditLog::query()->where('action', 'like', 'workspace.%')->count())->toBe(0);
});

it('switches a module on for a workspace, with what it requires, and says honestly who did it', function () {
    $workspace = Tenants::workspace();
    $admin = asSuperAdmin();

    expect(capabilitiesOf($workspace)['modules']['fx_projects']['state'])->toBe('available');

    $response = panel()->patchJson("/api/v1/admin/workspaces/{$workspace->id}/modules/fx_projects", ['enabled' => true])->assertOk()->assertContract();

    expect($response->json('meta.changed'))->toBe(['fx_ledger', 'fx_projects']);
    $modules = collect($response->json('data.modules'))->keyBy('key');
    expect($modules['fx_projects'])->toMatchArray(['state' => 'enabled', 'switched_on' => true, 'enabled_via' => 'manual', 'enabled_by' => $admin->id])
        ->and($modules['fx_ledger'])->toMatchArray(['state' => 'enabled', 'enabled_via' => 'manual', 'enabled_by' => $admin->id, 'required_by' => ['fx_projects']]);

    $rows = Tenants::within($workspace, fn () => WorkspaceModule::query()->where('enabled', true)->where('enabled_via', '!=', 'onboarding')->orderBy('module_key')->get());
    expect($rows->pluck('module_key')->all())->toBe(['fx_ledger', 'fx_projects'])
        ->and($rows->pluck('enabled_via')->unique()->all())->toBe(['manual'])
        ->and($rows->pluck('enabled_by')->unique()->all())->toBe([$admin->id]);

    $capabilities = capabilitiesOf($workspace);
    expect($capabilities['modules']['fx_projects']['state'])->toBe('enabled')
        ->and($capabilities['modules']['fx_ledger']['state'])->toBe('enabled')
        ->and(array_column($capabilities['nav'], 'key'))->toContain('ledger');

    $audit = lastAudit('workspace.module_enabled');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_id)->toBe($workspace->id)
        ->and($audit->changes)->toBe(['module' => 'fx_projects', 'changed' => ['fx_ledger', 'fx_projects']]);
    expect(activityOf($workspace))->toContain(['module.enabled', $admin->id]);

    // On already: nothing changes, nothing is written.
    panel()->patchJson("/api/v1/admin/workspaces/{$workspace->id}/modules/fx_projects", ['enabled' => true])->assertOk()->assertJsonPath('meta.changed', []);
    expect(AdminAuditLog::query()->where('action', 'workspace.module_enabled')->count())->toBe(1);
});

it('switches a module off, unless another module needs it', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');
    $admin = asSuperAdmin();

    $refused = panel()->patchJson("/api/v1/admin/workspaces/{$workspace->id}/modules/fx_ledger", ['enabled' => false])
        ->assertApiError(409, 'module_required')->assertContract();
    expect($refused->json('error.details'))->toBe(['module' => 'fx_ledger', 'dependants' => ['fx_projects']]);

    panel()->patchJson("/api/v1/admin/workspaces/{$workspace->id}/modules/fx_projects", ['enabled' => false])->assertOk()->assertContract()
        ->assertJsonPath('meta.changed', ['fx_projects']);
    $response = panel()->patchJson("/api/v1/admin/workspaces/{$workspace->id}/modules/fx_ledger", ['enabled' => false])->assertOk();

    expect(collect($response->json('data.modules'))->firstWhere('key', 'fx_ledger'))->toMatchArray(['state' => 'available', 'switched_on' => false]);
    $capabilities = capabilitiesOf($workspace);
    expect($capabilities['modules']['fx_ledger']['state'])->toBe('available')
        ->and(array_column($capabilities['nav'], 'key'))->not->toContain('ledger');
    expect(lastAudit('workspace.module_disabled')->changes)->toBe(['module' => 'fx_ledger', 'changed' => ['fx_ledger']])
        ->and(AdminAuditLog::query()->where('action', 'workspace.module_disabled')->count())->toBe(2);
    expect(activityOf($workspace))->toContain(['module.disabled', $admin->id]);
});

it('passes the module rules through as they are', function () {
    $personal = Tenants::workspace();
    $limited = Tenants::workspace();
    Features::plan($limited, ['fx_projects']);
    asSuperAdmin();

    $type = panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/fx_custody", ['enabled' => true])
        ->assertApiError(422, 'module_unavailable')->assertContract();
    expect($type->json('error.details'))->toBe(['module' => 'fx_custody', 'reason' => 'workspace_type']);

    $plan = panel()->patchJson("/api/v1/admin/workspaces/{$limited->id}/modules/fx_ledger", ['enabled' => true])->assertApiError(422, 'module_unavailable');
    expect($plan->json('error.details'))->toBe(['module' => 'fx_ledger', 'reason' => 'plan']);

    panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/fx_home", ['enabled' => false])->assertApiError(422, 'module_is_core')->assertContract();
    panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/no_such_module", ['enabled' => true])->assertApiError(404, 'not_found')->assertContract();
    // A system module is not a switch.
    panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/admin", ['enabled' => true])->assertApiError(404, 'not_found');
    panel()->patchJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0/modules/fx_ledger', ['enabled' => true])->assertApiError(404, 'not_found');

    panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/fx_ledger")->assertValidationFailed(['enabled'])->assertContract();
    panel()->patchJson("/api/v1/admin/workspaces/{$personal->id}/modules/fx_ledger", ['enabled' => 'sometimes'])->assertValidationFailed(['enabled']);

    expect(AdminAuditLog::query()->where('action', 'like', 'workspace.%')->count())->toBe(0)
        ->and(Tenants::within($personal, fn () => WorkspaceModule::query()->where('enabled_via', '!=', 'onboarding')->count()))->toBe(0);
});

it('closes a workspace for a reason and restores it with everything it had', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Nile Studio']);
    $owner = $workspace->owner;
    $member = Tenants::member($workspace, 'member');
    Features::enable($workspace, 'fx_ledger');
    $owner->forceFill(['last_workspace_id' => $workspace->id])->save();
    $admin = asSuperAdmin();

    $response = panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/close", ['reason' => ' Requested by the owner, ticket 812 '])->assertOk()->assertContract();

    expect($response->json('data.closed'))->toBeTrue()
        ->and($response->json('data.closed_at'))->not->toBeNull()
        ->and($response->json('data.members'))->toHaveCount(2)
        ->and(Workspace::query()->find($workspace->id))->toBeNull()
        ->and($owner->refresh()->last_workspace_id)->toBeNull();
    $audit = lastAudit('workspace.closed');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_id)->toBe($workspace->id)->and($audit->subject_label)->toBe('Nile Studio')
        ->and($audit->changes)->toBe(['reason' => 'Requested by the owner, ticket 812']);
    expect(activityOf($workspace))->toContain(['workspace.deleted', $admin->id]);

    panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/close", ['reason' => 'Once more'])->assertApiError(409, 'workspace_already_closed')->assertContract();
    panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk()->assertContract()->assertJsonPath('data.closed', true);

    // Closed for its members.
    Auth::forgetGuards();
    Tenants::as($this->withoutHeader('Origin'), $member, $workspace)->getJson('/api/v1/me/capabilities')->assertStatus(403);
    $this->withoutHeader('X-Workspace-Id');

    $restored = panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/restore")->assertOk()->assertContract();

    expect($restored->json('data'))->toMatchArray(['closed' => false, 'closed_at' => null, 'members_count' => 2])
        ->and(Workspace::query()->find($workspace->id))->not->toBeNull();
    expect(lastAudit('workspace.restored'))->admin_id->toBe($admin->id)->subject_id->toBe($workspace->id);
    expect(activityOf($workspace))->toContain(['workspace.restored', $admin->id]);
    expect(capabilitiesOf($workspace, $member)['modules']['fx_ledger']['state'])->toBe('enabled');

    panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/restore")->assertApiError(409, 'workspace_not_closed')->assertContract();
});

it('needs a reason to close a workspace', function () {
    $workspace = Tenants::workspace();
    asSuperAdmin();

    panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/close")->assertValidationFailed(['reason'])->assertContract();
    panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/close", ['reason' => 'no'])->assertValidationFailed(['reason']);
    panel()->postJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0/close', ['reason' => 'Requested'])->assertApiError(404, 'not_found');
    panel()->postJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0/restore')->assertApiError(404, 'not_found');

    expect($workspace->refresh()->trashed())->toBeFalse();
});
