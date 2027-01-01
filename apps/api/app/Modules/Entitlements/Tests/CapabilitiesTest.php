<?php

use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => registerFixtureModules());

/**
 * Only the fixture modules' part of a map, so the tests do not change with every module that is added.
 *
 * @param  array<string, mixed>  $map
 * @return array<string, mixed>
 */
function fixturesOf(array $map, string $prefix = 'fx_'): array
{
    return array_filter($map, fn (string $key) => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
}

it('answers the same from the cache', function () {
    $workspace = Tenants::workspace();
    $ask = fn () => Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    $built = $ask()->json();

    expect($ask()->json())->toBe($built);
});

it('tells the owner of a new workspace what there is', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = Tenants::workspace(null, ['base_currency' => 'EGP']);

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($response->json('workspace'))->toBe(['id' => $workspace->id, 'type' => 'personal', 'base_currency' => 'EGP', 'budget_mode' => $workspace->budget_mode])
        ->and($response->json('role'))->toBe('owner')
        ->and($response->json('permissions'))->toContain('tenancy.delete', 'entitlements.manage', 'fx_ledger.manage')
        ->and(fixturesOf($response->json('modules')))->toBe([
            'fx_home' => ['state' => 'enabled'],
            'fx_ledger' => ['state' => 'available'],
            'fx_projects' => ['state' => 'available'],
            'fx_invoices' => ['state' => 'available'],
            'fx_custody' => ['state' => 'unavailable', 'reason' => 'workspace_type'],
        ])
        // Platform modules are no features.
        ->and($response->json('modules'))->not->toHaveKeys(['auth', 'tenancy', 'entitlements'])
        ->and($response->json('nav'))->toBe([['key' => 'home', 'route' => '/app', 'icon' => 'home']])
        ->and($response->json('nav_more'))->toBe([
            ['key' => 'projects', 'module' => 'fx_projects'],
            ['key' => 'ledger', 'module' => 'fx_ledger'],
            ['key' => 'invoices', 'module' => 'fx_invoices'],
        ])
        ->and($response->json('widgets'))->toBe([['key' => 'balance', 'size' => 'lg']])
        ->and($response->json('quick_actions'))->toBe(['home.add'])
        ->and(fixturesOf($response->json('fields'), 'transaction.'))->toBe([
            'transaction.ledger' => false, 'transaction.project' => false, 'transaction.custody' => false,
        ])
        ->and($response->json('limits.ai_credits'))->toBe(['used' => 0, 'limit' => 100, 'period' => '2027-01'])
        ->and($response->json('limits.storage_bytes'))->toBe(['used' => 0, 'limit' => 1073741824, 'period' => null])
        ->and($response->json('limits.members'))->toBe(['used' => 1, 'limit' => 10, 'period' => null]);
});

it('builds navigation, dashboard, quick actions and fields from the modules that are on', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect(fixturesOf($response->json('modules')))->toMatchArray([
        'fx_ledger' => ['state' => 'enabled'], 'fx_projects' => ['state' => 'enabled'], 'fx_invoices' => ['state' => 'available'],
    ])
        // By the order the modules declare.
        ->and(array_column($response->json('nav'), 'key'))->toBe(['home', 'projects', 'ledger'])
        ->and($response->json('nav_more'))->toBe([['key' => 'invoices', 'module' => 'fx_invoices']])
        ->and(array_column($response->json('widgets'), 'size', 'key'))->toBe(['balance' => 'lg', 'ledger_total' => 'md', 'ledger_settings' => 'sm', 'projects_open' => 'sm'])
        ->and($response->json('quick_actions'))->toBe(['home.add', 'ledger.add', 'project.add'])
        ->and($response->json('quick_actions_more'))->toBe([])
        ->and(fixturesOf($response->json('fields'), 'transaction.'))->toBe([
            'transaction.ledger' => true, 'transaction.project' => true, 'transaction.custody' => false,
        ]);
});

it('gives a viewer what they may see and nothing to add', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');
    $viewer = Tenants::member($workspace, Role::VIEWER);

    $response = Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($response->json('role'))->toBe('viewer')
        ->and($response->json('permissions'))->toContain('fx_ledger.view')->not->toContain('fx_ledger.create', 'fx_ledger.manage', 'entitlements.manage')
        ->and(array_column($response->json('nav'), 'key'))->toBe(['home', 'projects', 'ledger'])
        // The widget that needs `manage` is gone, and so are the quick actions, which all add something.
        ->and(array_column($response->json('widgets'), 'key'))->toBe(['balance', 'ledger_total', 'projects_open'])
        ->and($response->json('quick_actions'))->toBe([])
        ->and($response->json('quick_actions_more'))->toBe([])
        ->and($response->json('fields')['transaction.project'])->toBeTrue();
});

it('offers the quick actions that are not among the member\'s own', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_ledger');
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $client->putJson('/api/v1/me/ui-prefs', ['quick_actions' => ['ledger.add']])->assertOk();

    $response = $client->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($response->json('quick_actions'))->toBe(['ledger.add'])
        ->and($response->json('quick_actions_more'))->toBe(['home.add']);
});

it('marks a module the member\'s role has nothing in as unavailable', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');
    $role = Tenants::role($workspace, 'Ledger clerk', ['fx_ledger.view', 'fx_ledger.create']);
    $clerk = Tenants::member($workspace, $role);

    $response = Tenants::as($this, $clerk, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($response->json('role'))->toBe('ledger_clerk')
        ->and($response->json('permissions'))->toEqualCanonicalizing(['fx_ledger.view', 'fx_ledger.create'])
        ->and(fixturesOf($response->json('modules')))->toBe([
            'fx_home' => ['state' => 'unavailable', 'reason' => 'role'],
            'fx_ledger' => ['state' => 'enabled'],
            'fx_projects' => ['state' => 'unavailable', 'reason' => 'role'],
            'fx_invoices' => ['state' => 'unavailable', 'reason' => 'role'],
            // The type of workspace is the stronger reason.
            'fx_custody' => ['state' => 'unavailable', 'reason' => 'workspace_type'],
        ])
        ->and($response->json('nav'))->toBe([['key' => 'ledger', 'route' => '/app/ledger', 'icon' => 'book']])
        ->and($response->json('nav_more'))->toBe([])
        ->and(array_column($response->json('widgets'), 'key'))->toBe(['ledger_total'])
        ->and($response->json('quick_actions'))->toBe(['ledger.add'])
        ->and(fixturesOf($response->json('fields'), 'transaction.'))->toBe([
            'transaction.ledger' => true, 'transaction.project' => false, 'transaction.custody' => false,
        ]);
});

it('follows the type of workspace and the plan', function () {
    $business = Tenants::workspace(null, ['type' => 'business']);
    Features::enable($business, 'fx_custody', 'fx_ledger');
    $client = Tenants::as($this, $business->owner, $business);

    $response = $client->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();
    expect($response->json('workspace.type'))->toBe('business')
        ->and($response->json('modules.fx_custody'))->toBe(['state' => 'enabled'])
        ->and($response->json('fields')['transaction.custody'])->toBeTrue();

    Features::plan($business, ['fx_ledger'], ['ai_credits' => null]);

    $response = $client->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();
    expect(fixturesOf($response->json('modules')))->toBe([
        'fx_home' => ['state' => 'enabled'],
        'fx_ledger' => ['state' => 'enabled'],
        'fx_projects' => ['state' => 'unavailable', 'reason' => 'plan'],
        'fx_invoices' => ['state' => 'unavailable', 'reason' => 'plan'],
        'fx_custody' => ['state' => 'unavailable', 'reason' => 'plan'],
    ])
        ->and(array_column($response->json('nav'), 'key'))->toBe(['home', 'ledger'])
        ->and($response->json('fields')['transaction.custody'])->toBeFalse()
        ->and($response->json('limits'))->toBe(['ai_credits' => ['used' => 0, 'limit' => null, 'period' => now('Africa/Cairo')->format('Y-m')]]);
});

it('answers empty maps as objects', function () {
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: []);

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($response->getContent())->toContain('"limits":{}');
});

it('applies what the member arranged for themself', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_invoices');
    $member = Tenants::member($workspace, Role::MEMBER);
    $client = Tenants::as($this, $member, $workspace);

    $client->putJson('/api/v1/me/ui-prefs', [
        'hidden_modules' => ['fx_projects'],
        'dashboard_layout' => ['order' => ['ledger_total', 'not_a_widget'], 'hidden' => ['balance']],
        'nav_order' => ['invoices', 'not_an_entry', 'home'],
        'quick_actions' => ['ledger.add', 'not_an_action', 'home.add'],
    ])->assertOk();

    $response = $client->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect(fixturesOf($response->json('modules')))->toMatchArray([
        'fx_ledger' => ['state' => 'enabled'], 'fx_projects' => ['state' => 'hidden'], 'fx_invoices' => ['state' => 'enabled'],
    ])
        // A hidden module is gone from this member's screen. It is still on: nothing under More offers it.
        ->and(array_column($response->json('nav'), 'key'))->toBe(['invoices', 'home', 'ledger'])
        ->and($response->json('nav_more'))->toBe([])
        ->and(array_column($response->json('widgets'), 'key'))->toBe(['ledger_total'])
        ->and($response->json('quick_actions'))->toBe(['ledger.add', 'home.add'])
        ->and($response->json('quick_actions_more'))->toBe([])
        ->and($response->json('fields')['transaction.project'])->toBeFalse()
        ->and($response->json('fields')['transaction.ledger'])->toBeTrue();

    // It is cosmetic: the owner sees everything, and the member's rights are what they were.
    $owner = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities');
    expect($owner->json('modules.fx_projects'))->toBe(['state' => 'enabled'])
        ->and($response->json('permissions'))->toContain('fx_projects.view', 'fx_projects.create');
});

it('reads the modules, the plan and the preferences once, then answers from the cache', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $client->getJson('/api/v1/me/capabilities')->assertOk();

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $client->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect(implode("\n", $queries))->not->toContain('user_ui_prefs')
        // Usage is never cached.
        ->toContain('usage_counters');
});

it('builds the capabilities again when modules, plan, role or preferences change', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace, Role::MEMBER);
    $owner = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $asMember = fn () => Tenants::as($this, $member, $workspace);
    $nav = fn ($client) => array_column($client->getJson('/api/v1/me/capabilities')->assertOk()->json('nav'), 'key');

    expect($nav($owner()))->toBe(['home'])->and($nav($asMember()))->toBe(['home']);

    // A module is switched on: every member sees it.
    $owner()->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])->assertOk();
    expect($nav($owner()))->toBe(['home', 'ledger'])->and($nav($asMember()))->toBe(['home', 'ledger']);

    // One member's preferences: only theirs.
    $asMember()->putJson('/api/v1/me/ui-prefs', ['hidden_modules' => ['fx_ledger']])->assertOk();
    expect($nav($asMember()))->toBe(['home'])->and($nav($owner()))->toBe(['home', 'ledger']);
    $asMember()->putJson('/api/v1/me/ui-prefs', [])->assertOk();
    expect($nav($asMember()))->toBe(['home', 'ledger']);

    // The member's role changes.
    $role = Tenants::role($workspace, 'Home only', ['fx_home.view']);
    $memberId = $owner()->getJson('/api/v1/members')->collect('data')->firstWhere('user.id', $member->id)['id'];
    $owner()->patchJson("/api/v1/members/{$memberId}", ['role_id' => $role->id])->assertOk();
    expect($nav($asMember()))->toBe(['home']);

    // The role itself changes.
    $owner()->patchJson("/api/v1/roles/{$role->id}", ['name' => 'Home only', 'permissions' => ['fx_home.view', 'fx_ledger.view']])->assertOk();
    expect($nav($asMember()))->toBe(['home', 'ledger']);

    // The plan changes.
    Features::plan($workspace, []);
    expect($nav($owner()))->toBe(['home'])->and($nav($asMember()))->toBe(['home']);

    // The plan it is on is edited (the super-admin does that).
    $plan = Features::plan($workspace);
    expect($nav($owner()))->toBe(['home', 'ledger']);
    $plan->update(['modules' => []]);
    app(WorkspaceEntitlements::class)->forget();
    expect($nav($owner()))->toBe(['home'])->and($nav($asMember()))->toBe(['home']);

    // Usage is always fresh.
    Features::plan($workspace, limits: ['ai_credits' => 9]);
    Tenants::within($workspace, fn () => app(Quota::class)->consume('ai_credits', 4));
    expect($owner()->getJson('/api/v1/me/capabilities')->json('limits.ai_credits'))->toBe(['used' => 4, 'limit' => 9, 'period' => '2027-01']);
});

it('keeps the capabilities of two workspaces apart', function () {
    $first = Tenants::workspace();
    $second = Tenants::workspace(null, ['type' => 'business']);
    $user = Tenants::member($first, Role::VIEWER);
    Tenants::member($second, Role::ADMIN, $user);
    Features::enable($first, 'fx_ledger');
    Tenants::as($this, $user, $first)->putJson('/api/v1/me/ui-prefs', ['hidden_modules' => ['fx_ledger']])->assertOk();

    $inFirst = Tenants::as($this, $user, $first)->getJson('/api/v1/me/capabilities')->assertOk();
    $inSecond = Tenants::as($this, $user, $second)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();

    expect($inFirst->json('role'))->toBe('viewer')
        ->and($inFirst->json('modules.fx_ledger'))->toBe(['state' => 'hidden'])
        ->and($inSecond->json('workspace.id'))->toBe($second->id)
        ->and($inSecond->json('role'))->toBe('admin')
        ->and($inSecond->json('modules.fx_ledger'))->toBe(['state' => 'available'])
        ->and($inSecond->json('modules.fx_custody'))->toBe(['state' => 'available']);

    Tenants::as($this, $second->owner, $first)->getJson('/api/v1/me/capabilities')->assertApiError(403, 'workspace_forbidden')->assertContract();
    Tenants::as($this, $user, 'not-a-workspace')->getJson('/api/v1/me/capabilities')->assertApiError(403, 'workspace_forbidden');
});
