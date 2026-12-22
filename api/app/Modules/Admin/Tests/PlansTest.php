<?php

use App\Modules\Admin\Actions\DeletePlan;
use App\Modules\Admin\Actions\SavePlan;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => registerAdminFixtureModules());

const NO_SUCH_PLAN = '/api/v1/admin/plans/01jabcdefghjkmnpqrstvwxyz0';

function defaultPlan(): Plan
{
    return Plan::query()->where('is_default', true)->sole();
}

it('lists the plans, the default first, each with the open workspaces on it', function () {
    $pro = Features::plan(Tenants::workspace(), ['fx_ledger'], ['members' => 3]);
    $closed = Tenants::workspace();
    $closed->delete();
    Tenants::workspace();
    asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/plans')->assertOk()->assertContract();

    expect(array_column($response->json('data'), 'key'))->toBe(['free', $pro->key]);
    expect($response->json('data.0'))->toMatchArray(['is_default' => true, 'all_modules' => true, 'modules' => [], 'workspaces_count' => 1])
        ->and($response->json('data.0.limits.members'))->toBe(10)
        ->and($response->json('data.1'))->toMatchArray(['is_default' => false, 'all_modules' => false, 'modules' => ['fx_ledger'], 'workspaces_count' => 1])
        // Every metric has a row, limited or not.
        ->and($response->json('data.1.limits'))->toEqual(['ai_credits' => null, 'storage_bytes' => null, 'webhook_events' => null, 'api_requests' => null, 'members' => 3]);

    panel()->getJson('/api/v1/admin/plans/'.$pro->id)->assertOk()->assertContract()->assertJsonPath('data.key', $pro->key)->assertJsonPath('data.workspaces_count', 1);
    panel()->getJson(NO_SUCH_PLAN)->assertApiError(404, 'not_found')->assertContract();
});

it('says what a plan can be made of', function () {
    asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/plan-options')->assertOk()->assertContract();

    expect($response->json('data.metrics'))->toBe([
        ['key' => 'ai_credits', 'period' => 'month'],
        ['key' => 'webhook_events', 'period' => 'month'],
        ['key' => 'api_requests', 'period' => 'day'],
        ['key' => 'storage_bytes', 'period' => 'total'],
        ['key' => 'members', 'period' => 'count'],
    ]);
    $modules = collect($response->json('data.modules'))->keyBy('key');
    expect($modules['fx_home']['core'])->toBeTrue()
        ->and($modules['fx_projects'])->toBe(['key' => 'fx_projects', 'core' => false, 'requires' => ['fx_ledger'], 'workspace_types' => ['personal', 'business']])
        ->and($modules['fx_custody']['workspace_types'])->toBe(['business'])
        // Platform modules are not features.
        ->and($modules->keys()->all())->not->toContain('admin', 'auth', 'tenancy', 'entitlements');
});

it('creates a plan and writes it to the audit log', function () {
    $admin = asSuperAdmin();

    $response = panel()->postJson('/api/v1/admin/plans', [
        'key' => 'pro_2027', 'name' => 'برو', 'modules' => ['fx_projects', 'fx_ledger'], 'limits' => ['ai_credits' => 500, 'members' => 0, 'api_requests' => null],
    ])->assertCreated()->assertContract();

    expect($response->json('data'))->toMatchArray(['key' => 'pro_2027', 'name' => 'برو', 'is_default' => false, 'all_modules' => false, 'modules' => ['fx_ledger', 'fx_projects'], 'workspaces_count' => 0])
        ->and($response->json('data.limits'))->toEqual(['ai_credits' => 500, 'members' => 0, 'api_requests' => null, 'storage_bytes' => null, 'webhook_events' => null]);
    $audit = lastAudit('plan.created');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_type)->toBe('plan')
        ->and($audit->subject_id)->toBe($response->json('data.id'))->and($audit->subject_label)->toBe('pro_2027')
        ->and($audit->changes['modules'])->toBe(['fx_ledger', 'fx_projects']);

    // The least a plan needs: no modules beyond the core ones, nothing limited.
    $bare = panel()->postJson('/api/v1/admin/plans', ['key' => 'bare', 'name' => 'Bare'])->assertCreated()->assertContract();
    expect($bare->json('data'))->toMatchArray(['all_modules' => false, 'modules' => []])
        ->and(array_filter($bare->json('data.limits'), fn ($limit) => $limit !== null))->toBe([]);
    panel()->postJson('/api/v1/admin/plans', ['key' => 'everything', 'name' => 'Everything', 'all_modules' => true])->assertCreated()->assertJsonPath('data.all_modules', true)->assertJsonPath('data.modules', []);
    expect(Plan::query()->where('key', 'everything')->sole()->modules)->toBe(['*']);
});

it('refuses a plan that breaks a rule, each on its field', function (array $data, string $field) {
    asSuperAdmin();

    panel()->postJson('/api/v1/admin/plans', [...['key' => 'pro', 'name' => 'Pro'], ...$data])->assertValidationFailed([$field])->assertContract();

    expect(Plan::query()->count())->toBe(1)->and(lastAudit('plan.created'))->toBeNull();
})->with([
    'no key' => [['key' => ''], 'key'],
    'a key that is taken' => [['key' => 'free'], 'key'],
    'a key with spaces' => [['key' => 'Pro Plan'], 'key'],
    'a key that is too long' => [['key' => str_repeat('a', 65)], 'key'],
    'no name' => [['name' => '  '], 'name'],
    'a name that is too long' => [['name' => str_repeat('a', 101)], 'name'],
    'a module that does not exist' => [['modules' => ['nothing']], 'modules.0'],
    'a core module' => [['modules' => ['fx_home']], 'modules.0'],
    'a platform module' => [['modules' => ['admin']], 'modules.0'],
    'the wildcard as a module' => [['modules' => ['*']], 'modules.0'],
    'a module twice' => [['modules' => ['fx_ledger', 'fx_ledger']], 'modules.0'],
    'an unknown metric' => [['limits' => ['wishes' => 3]], 'limits.wishes'],
    'a negative limit' => [['limits' => ['members' => -1]], 'limits.members'],
    'a fraction' => [['limits' => ['members' => 1.5]], 'limits.members'],
    'limits that are not a map' => [['limits' => 'many'], 'limits'],
    'a default that is not yes or no' => [['is_default' => 'maybe'], 'is_default'],
]);

it('changes only what is sent', function () {
    $plan = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => ['fx_ledger'], 'limits' => ['ai_credits' => 500]]);
    $admin = asSuperAdmin();

    $response = panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['name' => 'Pro+'])->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray(['key' => 'pro', 'name' => 'Pro+', 'modules' => ['fx_ledger']])
        ->and($response->json('data.limits.ai_credits'))->toBe(500)
        ->and(lastAudit('plan.updated')->admin_id)->toBe($admin->id)
        ->and(lastAudit('plan.updated')->changes)->toEqual(['name' => ['old' => 'Pro', 'new' => 'Pro+']]);

    // The same again is no change.
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['name' => 'Pro+', 'modules' => ['fx_ledger']])->assertOk();
    expect(AdminAuditLog::query()->where('action', 'plan.updated')->count())->toBe(1);

    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['key' => 'other'])->assertValidationFailed(['key'])->assertContract();
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['name' => ''])->assertValidationFailed(['name']);
    panel()->patchJson(NO_SUCH_PLAN, ['name' => 'X'])->assertApiError(404, 'not_found')->assertContract();

    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['all_modules' => true])->assertOk()->assertJsonPath('data.all_modules', true);
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['modules' => ['fx_projects']])->assertOk()->assertJsonPath('data.all_modules', false)->assertJsonPath('data.modules', ['fx_projects']);
});

it('records the step from "not limited" to a limit of zero, and back', function () {
    $plan = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => [], 'limits' => ['ai_credits' => null, 'members' => 5]]);
    asSuperAdmin();

    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['limits' => ['ai_credits' => 0, 'members' => 5]])->assertOk()->assertJsonPath('data.limits.ai_credits', 0);
    expect(lastAudit('plan.updated')->changes['limits']['old']['ai_credits'])->toBeNull()
        ->and(lastAudit('plan.updated')->changes['limits']['new']['ai_credits'])->toBe(0);

    // Sent limits replace them all.
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['limits' => ['ai_credits' => null]])->assertOk()->assertJsonPath('data.limits.ai_credits', null)->assertJsonPath('data.limits.members', null);
    expect(AdminAuditLog::query()->where('action', 'plan.updated')->count())->toBe(2);
});

it('reaches the workspaces of the plan at once', function () {
    $workspace = Tenants::workspace();
    $plan = Features::plan($workspace, ['fx_ledger', 'fx_projects'], ['ai_credits' => 100]);
    Features::enable($workspace, 'fx_projects');
    $bystander = Tenants::workspace();
    Features::enable($bystander, 'fx_projects');
    asSuperAdmin();

    $before = capabilitiesOf($workspace);
    expect($before['modules']['fx_projects']['state'])->toBe('enabled')->and($before['limits']['ai_credits']['limit'])->toBe(100);

    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['modules' => ['fx_ledger'], 'limits' => ['ai_credits' => 5]])->assertOk();

    $after = capabilitiesOf($workspace);
    expect($after['modules']['fx_projects'])->toBe(['state' => 'unavailable', 'reason' => 'plan'])
        ->and($after['modules']['fx_ledger']['state'])->toBe('enabled')
        ->and($after['limits']['ai_credits']['limit'])->toBe(5)
        ->and(capabilitiesOf($bystander)['modules']['fx_projects']['state'])->toBe('enabled');

    // It was only hidden: the module comes back with the plan.
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['all_modules' => true])->assertOk();
    expect(capabilitiesOf($workspace)['modules']['fx_projects']['state'])->toBe('enabled');
});

it('keeps exactly one default plan', function () {
    $free = defaultPlan();
    asSuperAdmin();

    panel()->patchJson('/api/v1/admin/plans/'.$free->id, ['is_default' => false])->assertValidationFailed(['is_default'])->assertContract();
    expect(defaultPlan()->id)->toBe($free->id);

    $created = panel()->postJson('/api/v1/admin/plans', ['key' => 'starter', 'name' => 'Starter', 'is_default' => true])->assertCreated()->assertJsonPath('data.is_default', true);
    expect(defaultPlan()->id)->toBe($created->json('data.id'));

    // The next workspace starts on it; an existing one stays where it was.
    $workspace = Tenants::workspace();
    panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk()->assertJsonPath('data.plan.key', 'starter');

    panel()->patchJson('/api/v1/admin/plans/'.$free->id, ['is_default' => true])->assertOk()->assertJsonPath('data.is_default', true);
    expect(defaultPlan()->id)->toBe($free->id)
        ->and(lastAudit('plan.updated')->changes)->toEqual(['is_default' => ['old' => false, 'new' => true]]);
});

it('turns what only the database can refuse into a validation error', function () {
    $admin = superAdmin();
    $save = app(SavePlan::class);

    // Two admins take the same key: the request of the second passed its check a moment before the first was saved.
    expect(fn () => $save->handle($admin, null, ['key' => 'free', 'name' => 'Second']))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('key'));
    // Another plan became the default in the same moment, unseen by this one's update.
    Plan::updating(function (Plan $plan): void {
        if ($plan->key === 'pro') {
            Plan::query()->where('key', 'free')->toBase()->update(['is_default' => true]);
        }
    });
    $pro = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => [], 'limits' => []]);
    expect(fn () => $save->handle($admin, $pro, ['is_default' => true]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('is_default'));

    expect(defaultPlan()->key)->toBe('free')->and(lastAudit('plan.created'))->toBeNull()->and(lastAudit('plan.updated'))->toBeNull();
});

it('deletes a plan nobody uses, and keeps the default and the used ones', function () {
    $workspace = Tenants::workspace();
    $used = Features::plan($workspace);
    $unused = Plan::query()->create(['key' => 'old', 'name' => 'Old', 'modules' => [], 'limits' => []]);
    $admin = asSuperAdmin();

    panel()->deleteJson('/api/v1/admin/plans/'.defaultPlan()->id)->assertApiError(409, 'plan_is_default')->assertContract();
    $refused = panel()->deleteJson('/api/v1/admin/plans/'.$used->id)->assertApiError(409, 'plan_in_use')->assertContract();
    expect($refused->json('error.details'))->toBe(['workspaces' => 1]);

    // Moved off it: the subscription is still that workspace's history.
    panel()->putJson("/api/v1/admin/workspaces/{$workspace->id}/plan", ['plan_id' => defaultPlan()->id])->assertOk();
    expect(panel()->deleteJson('/api/v1/admin/plans/'.$used->id)->assertApiError(409, 'plan_in_use')->json('error.details'))->toBe(['workspaces' => 0]);

    panel()->deleteJson('/api/v1/admin/plans/'.$unused->id)->assertNoContent()->assertContract();
    panel()->deleteJson('/api/v1/admin/plans/'.$unused->id)->assertApiError(404, 'not_found')->assertContract();

    expect(Plan::query()->pluck('key')->all())->toEqualCanonicalizing(['free', $used->key])
        ->and(lastAudit('plan.deleted')->admin_id)->toBe($admin->id)
        ->and(lastAudit('plan.deleted')->subject_label)->toBe('old')
        ->and(AdminAuditLog::query()->where('action', 'plan.deleted')->count())->toBe(1);
});

it('answers plan_in_use when a workspace is put on the plan at the moment it is deleted', function () {
    $workspace = Tenants::workspace();
    $plan = Plan::query()->create(['key' => 'old', 'name' => 'Old', 'modules' => [], 'limits' => []]);
    asSuperAdmin();
    Plan::deleting(fn (Plan $deleting) => Tenants::within($workspace, fn () => WorkspaceSubscription::query()->where('status', 'active')->update(['plan_id' => $deleting->id])));

    panel()->deleteJson('/api/v1/admin/plans/'.$plan->id)->assertApiError(409, 'plan_in_use');

    expect(Plan::query()->find($plan->id))->not->toBeNull()->and(lastAudit('plan.deleted'))->toBeNull();
});

it('shows every feature module with the plans that include it and the workspaces that have it on', function () {
    $free = Tenants::workspace(null, ['type' => 'business']);
    Features::enable($free, 'fx_projects', 'fx_custody');
    $limited = Tenants::workspace();
    Features::enable($limited, 'fx_projects');
    // Still switched on, but the new plan has only one of the two.
    $plan = Features::plan($limited, ['fx_ledger']);
    $closed = Tenants::workspace();
    Features::enable($closed, 'fx_ledger');
    $closed->delete();
    asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/modules')->assertOk()->assertContract();

    expect($response->json('meta.workspaces'))->toBe(2);
    $modules = collect($response->json('data'))->keyBy('key');
    expect($modules->keys()->all())->toBe(array_keys(app(ModuleRegistry::class)->features()))
        ->and($modules['fx_home'])->toMatchArray(['core' => true, 'workspaces_enabled' => 2])
        ->and($modules['fx_home']['plans'])->toEqualCanonicalizing(['free', $plan->key])
        ->and($modules['fx_ledger'])->toMatchArray(['core' => false, 'workspaces_enabled' => 2, 'required_by' => ['fx_projects']])
        ->and($modules['fx_ledger']['plans'])->toEqualCanonicalizing(['free', $plan->key])
        ->and($modules['fx_projects'])->toMatchArray(['workspaces_enabled' => 1, 'plans' => ['free'], 'requires' => ['fx_ledger']])
        ->and($modules['fx_custody'])->toMatchArray(['workspaces_enabled' => 1, 'workspace_types' => ['business']]);
});

/** The SQL of the queries the callback runs. */
function queriesOf(Closure $callback): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();

    return $queries;
}

it('looks at the plan again, under a lock, before it deletes it', function () {
    $admin = superAdmin();
    $plan = Plan::query()->create(['key' => 'old', 'name' => 'Old', 'modules' => [], 'limits' => []]);
    // Another admin made it the default after this one read it.
    app(SavePlan::class)->handle($admin, Plan::query()->findOrFail($plan->id), ['is_default' => true]);

    $queries = queriesOf(fn () => expect(fn () => app(DeletePlan::class)->handle($admin, $plan))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('plan_is_default')));

    expect(defaultPlan()->id)->toBe($plan->id)
        ->and($queries[0])->toContain('from "plans"')->toEndWith('for update')
        ->and(lastAudit('plan.deleted'))->toBeNull();
});

it('makes nothing the default that was deleted or changed since it was read', function () {
    $admin = superAdmin();
    $free = defaultPlan();
    $gone = Plan::query()->create(['key' => 'gone', 'name' => 'Gone', 'modules' => [], 'limits' => []]);
    $stale = Plan::query()->findOrFail($gone->id);
    app(DeletePlan::class)->handle($admin, $gone);

    $queries = queriesOf(fn () => expect(fn () => app(SavePlan::class)->handle($admin, $stale, ['is_default' => true]))
        ->toThrow(fn (ApiException $e) => expect($e->status)->toBe(404)));
    // The one default there was is still there.
    expect(defaultPlan()->id)->toBe($free->id)
        ->and($queries[0])->toContain('from "plans"')->toEndWith('for update');

    // A save that read the plan before it became the default does not take the flag away unseen.
    $pro = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => [], 'limits' => []]);
    $stale = Plan::query()->findOrFail($pro->id);
    app(SavePlan::class)->handle($admin, $pro, ['is_default' => true]);
    app(SavePlan::class)->handle($admin, $stale, ['name' => 'Pro plus']);
    expect(defaultPlan()->name)->toBe('Pro plus')
        ->and(fn () => app(SavePlan::class)->handle($admin, $stale, ['is_default' => false]))->toThrow(ValidationException::class);
});
