<?php

use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

/*
 * In production the application's database role is no superuser, so row-level security applies to it. The other tests
 * run as a superuser, who would not notice a query that forgot which workspace it is about.
 */

beforeEach(function () {
    registerAdminFixtureModules();
    $this->studio = Tenants::workspace(User::factory()->create(['name' => 'Laila']), ['name' => 'Nile Studio', 'type' => 'business']);
    $this->guest = Tenants::member($this->studio, 'viewer');
    $this->home = Tenants::workspace(null, ['name' => 'Home']);
    Features::enable($this->studio, 'fx_projects');
    Tenants::within($this->studio, fn () => UsageCounter::query()->create(['metric' => 'ai_credits', 'period' => now($this->studio->timezone)->format('Y-m'), 'value' => 40]));
    $this->pro = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => ['*'], 'limits' => ['members' => 50]]);
    $this->admin = asSuperAdmin();

    RestrictedDatabaseRole::assume();
    expect(DB::scalar('select rolsuper from pg_roles where rolname = current_user'))->toBeFalse()
        // The policies do hold: without a workspace there is nothing to see.
        ->and(DB::table('workspace_members')->count())->toBe(0);
});

it('reads everything the panel shows', function () {
    $list = panel()->getJson('/api/v1/admin/workspaces?sort=name')->assertOk()->assertContract();
    expect(array_column($list->json('data'), 'members_count', 'name'))->toBe(['Home' => 1, 'Nile Studio' => 2])
        ->and(array_column(array_column($list->json('data'), 'plan'), 'key'))->toBe(['free', 'free']);
    expect(panel()->getJson('/api/v1/admin/workspaces?filter[member_id]='.$this->guest->id)->assertOk()->json('data.*.name'))->toBe(['Nile Studio'])
        ->and(panel()->getJson('/api/v1/admin/workspaces?search=laila&filter[plan_id]='.Plan::default()->id)->assertOk()->json('data.*.name'))->toBe(['Nile Studio']);

    $workspace = panel()->getJson('/api/v1/admin/workspaces/'.$this->studio->id)->assertOk()->assertContract();
    expect($workspace->json('data.members'))->toHaveCount(2)
        ->and(collect($workspace->json('data.usage'))->firstWhere('metric', 'ai_credits')['used'])->toBe(40)
        ->and(collect($workspace->json('data.usage'))->firstWhere('metric', 'members')['used'])->toBe(2)
        ->and(collect($workspace->json('data.modules'))->firstWhere('key', 'fx_projects')['state'])->toBe('enabled');

    expect(panel()->getJson('/api/v1/admin/users')->assertOk()->json('data'))->toHaveCount(4)
        ->and(panel()->getJson('/api/v1/admin/users/'.$this->guest->id)->assertOk()->assertContract()->json('data.workspaces.0'))->toMatchArray(['name' => 'Nile Studio'])
        ->and(panel()->getJson('/api/v1/admin/users/'.$this->guest->id)->json('data.workspaces.0.role.key'))->toBe('viewer');

    expect(collect(panel()->getJson('/api/v1/admin/plans')->assertOk()->json('data'))->firstWhere('key', 'free')['workspaces_count'])->toBe(2)
        ->and(collect(panel()->getJson('/api/v1/admin/modules')->assertOk()->json('data'))->firstWhere('key', 'fx_ledger')['workspaces_enabled'])->toBe(1);
    panel()->getJson('/api/v1/admin/plan-options')->assertOk();
    panel()->getJson('/api/v1/admin/session')->assertOk();
    expect(panel()->getJson('/api/v1/admin/audit-log')->assertOk()->json('data'))->toHaveCount(1);
});

it('makes every change to a workspace, in its own rows and its own activity log', function () {
    $url = '/api/v1/admin/workspaces/'.$this->studio->id;

    panel()->putJson($url.'/plan', ['plan_id' => $this->pro->id])->assertOk()->assertJsonPath('data.plan.key', 'pro');
    panel()->patchJson($url.'/modules/fx_custody', ['enabled' => true])->assertOk()->assertJsonPath('meta.changed', ['fx_custody']);
    panel()->patchJson($url.'/modules/fx_ledger', ['enabled' => false])->assertApiError(409, 'module_required');
    panel()->patchJson($url.'/modules/fx_projects', ['enabled' => false])->assertOk();
    panel()->postJson($url.'/close', ['reason' => 'Requested by the owner'])->assertOk()->assertJsonPath('data.closed', true);
    panel()->postJson($url.'/restore')->assertOk()->assertJsonPath('data.closed', false);

    $mine = array_column(array_filter(activityOf($this->studio), fn (array $entry): bool => $entry[1] === $this->admin->id), 0);
    expect($mine)->toBe(['subscription.started', 'module.enabled', 'module.disabled', 'workspace.deleted', 'workspace.restored'])
        ->and(array_column(activityOf($this->home), 1))->not->toContain($this->admin->id);
    panel()->getJson('/api/v1/admin/workspaces/'.$this->home->id)->assertJsonPath('data.plan.key', 'free');
    foreach (['plan_changed', 'module_enabled', 'module_disabled', 'closed', 'restored'] as $verb) {
        expect(lastAudit('workspace.'.$verb)?->subject_id)->toBe($this->studio->id);
    }

    // Used once, so the foreign key and the check both see the subscription.
    panel()->putJson($url.'/plan', ['plan_id' => Plan::default()->id])->assertOk();
    panel()->deleteJson('/api/v1/admin/plans/'.$this->pro->id)->assertApiError(409, 'plan_in_use');
});

it('changes plans and users, and acts as a user', function () {
    $plan = panel()->postJson('/api/v1/admin/plans', ['key' => 'starter', 'name' => 'Starter', 'is_default' => true])->assertCreated()->json('data.id');
    panel()->patchJson('/api/v1/admin/plans/'.$plan, ['name' => 'Start'])->assertOk();
    panel()->patchJson('/api/v1/admin/plans/'.$this->pro->id, ['is_default' => true])->assertOk();
    panel()->deleteJson('/api/v1/admin/plans/'.$plan)->assertNoContent();

    panel()->postJson("/api/v1/admin/users/{$this->guest->id}/sign-out")->assertOk();
    panel()->postJson("/api/v1/admin/users/{$this->guest->id}/suspend", ['reason' => 'Chargeback fraud'])->assertOk();
    panel()->postJson("/api/v1/admin/users/{$this->guest->id}/restore")->assertOk();

    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->studio->owner_id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
    $member = panel()->withHeader('X-Workspace-Id', $this->studio->id)->getJson('/api/v1/members')->assertOk()->json('data');
    expect($member)->toHaveCount(2);
    panel()->patchJson('/api/v1/workspaces/'.$this->studio->id, ['name' => 'Fixed'])->assertOk();
    expect(Tenants::within($this->studio, fn () => ActivityLog::query()->where('action', 'workspace.updated')->sole()->impersonated_by))->toBe($this->admin->id);
    panel()->withoutHeader('X-Workspace-Id')->deleteJson('/api/v1/impersonation')->assertNoContent()->assertHeader('X-Impersonation-Ended', 'admin');
    panel()->getJson('/api/v1/admin/session')->assertOk();
});
