<?php

use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    registerFixtureModules();
    Route::middleware(['api', 'tenant', 'module:fx_ledger'])->get('/api/v1/_test/ledger', fn () => response()->json(['ok' => true]));
    Route::middleware(['api', 'tenant', 'module:fx_home'])->get('/api/v1/_test/home', fn () => response()->json(['ok' => true]));
});

it('lists every feature module with its state, and no platform module', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_projects');

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/modules')->assertOk()->assertContract();

    expect(array_column($response->json('data'), 'key'))->not->toContain('auth', 'tenancy', 'entitlements');
    $modules = fixtureModules($response->json('data'));
    expect(array_keys($modules))->toBe(['fx_home', 'fx_ledger', 'fx_projects', 'fx_invoices', 'fx_custody'])
        ->and($modules['fx_home'])->toMatchArray(['core' => true, 'state' => 'enabled', 'enabled' => true, 'enabled_via' => null])
        ->and($modules['fx_ledger'])->toMatchArray([
            'core' => false, 'state' => 'enabled', 'reason' => null, 'enabled' => true, 'enabled_via' => 'manual',
            'requires' => [], 'required_by' => ['fx_projects'], 'workspace_types' => ['personal', 'business'], 'hidden' => false,
        ])
        ->and($modules['fx_projects'])->toMatchArray(['state' => 'enabled', 'requires' => ['fx_ledger'], 'required_by' => []])
        ->and($modules['fx_invoices'])->toMatchArray(['state' => 'available', 'enabled' => false, 'enabled_via' => null])
        ->and($modules['fx_custody'])->toMatchArray(['state' => 'unavailable', 'reason' => 'workspace_type', 'enabled' => false]);
});

it('switches a module on together with everything it requires', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $response = $client->patchJson('/api/v1/modules/fx_invoices', ['enabled' => true])->assertOk()->assertContract();

    expect($response->json('meta.changed'))->toBe(['fx_ledger', 'fx_projects', 'fx_invoices']);
    $modules = fixtureModules($response->json('data'));
    expect(array_column($modules, 'enabled', 'key'))->toBe([
        'fx_home' => true, 'fx_ledger' => true, 'fx_projects' => true, 'fx_invoices' => true, 'fx_custody' => false,
    ]);

    Tenants::within($workspace, function () use ($workspace) {
        $row = WorkspaceModule::query()->where('module_key', 'fx_projects')->sole();
        expect($row->enabled)->toBeTrue()
            ->and($row->enabled_via)->toBe('manual')
            ->and($row->enabled_by)->toBe($workspace->owner_id)
            ->and($row->enabled_at)->not->toBeNull()
            ->and(ActivityLog::query()->where('action', 'module.enabled')->orderBy('id')->get()->map(fn (ActivityLog $log) => $log->changes['module'])->all())
            ->toBe(['fx_ledger', 'fx_projects', 'fx_invoices']);
    });

    // Switching on what is on already changes nothing.
    expect($client->patchJson('/api/v1/modules/fx_projects', ['enabled' => true])->assertOk()->json('meta.changed'))->toBe([]);
    Tenants::within($workspace, fn () => expect(ActivityLog::query()->where('action', 'module.enabled')->count())->toBe(3));
});

it('refuses to switch off a module that modules which are on require', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_invoices');
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])
        ->assertApiError(409, 'module_required')->assertContract()
        ->assertJsonPath('error.details', ['module' => 'fx_ledger', 'dependants' => ['fx_projects', 'fx_invoices']]);

    // From the outside in, it works.
    expect($client->patchJson('/api/v1/modules/fx_invoices', ['enabled' => false])->assertOk()->assertContract()->json('meta.changed'))->toBe(['fx_invoices']);
    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])
        ->assertApiError(409, 'module_required')->assertJsonPath('error.details.dependants', ['fx_projects']);
    $client->patchJson('/api/v1/modules/fx_projects', ['enabled' => false])->assertOk();
    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])->assertOk();

    expect($client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])->assertOk()->json('meta.changed'))->toBe([]);
});

it('keeps the row and the history when a module is switched off, and switches it on again', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_ledger');
    Features::disable($workspace, 'fx_ledger');

    Tenants::within($workspace, function () {
        expect(WorkspaceModule::query()->where('module_key', 'fx_ledger')->sole()->enabled)->toBeFalse()
            ->and(ActivityLog::query()->where('action', 'module.disabled')->sole()->changes)->toEqual(['module' => 'fx_ledger']);
    });

    Features::enable($workspace, 'fx_ledger');
    Tenants::within($workspace, fn () => expect(WorkspaceModule::query()->where('module_key', 'fx_ledger')->sole()->enabled)->toBeTrue());
});

it('answers 403 module_disabled on the routes of a module that is off, and never for a core module', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->getJson('/api/v1/_test/ledger')->assertApiError(403, 'module_disabled')->assertJsonPath('error.details.module', 'fx_ledger');
    $client->getJson('/api/v1/_test/home')->assertOk();

    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])->assertOk();
    $client->getJson('/api/v1/_test/ledger')->assertOk();

    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])->assertOk();
    $client->getJson('/api/v1/_test/ledger')->assertApiError(403, 'module_disabled');
});

it('cannot switch a core module, a platform module or a module that does not exist', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->patchJson('/api/v1/modules/fx_home', ['enabled' => false])->assertApiError(422, 'module_is_core')->assertContract();
    expect($client->patchJson('/api/v1/modules/fx_home', ['enabled' => true])->assertOk()->json('meta.changed'))->toBe([]);

    foreach (['tenancy', 'entitlements', 'nothing_here'] as $key) {
        $client->patchJson("/api/v1/modules/{$key}", ['enabled' => true])->assertApiError(404, 'not_found')->assertContract();
        $client->patchJson("/api/v1/modules/{$key}", ['enabled' => false])->assertApiError(404, 'not_found');
    }

    $client->patchJson('/api/v1/modules/fx_ledger', [])->assertValidationFailed(['enabled'])->assertContract();
    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => 'maybe'])->assertValidationFailed(['enabled']);
});

it('refuses a module that does not fit the type of workspace', function () {
    $personal = Tenants::workspace();
    $business = Tenants::workspace(null, ['type' => 'business']);

    Tenants::as($this, $personal->owner, $personal)->patchJson('/api/v1/modules/fx_custody', ['enabled' => true])
        ->assertApiError(422, 'module_unavailable')->assertContract()
        ->assertJsonPath('error.details', ['module' => 'fx_custody', 'reason' => 'workspace_type']);

    $response = Tenants::as($this, $business->owner, $business)->patchJson('/api/v1/modules/fx_custody', ['enabled' => true])->assertOk();
    expect(fixtureModules($response->json('data'))['fx_custody']['state'])->toBe('enabled');
});

it('refuses a module the plan does not include, also when another module needs it', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_ledger');
    Features::plan($workspace, ['fx_projects', 'fx_invoices']);
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $modules = fixtureModules($client->getJson('/api/v1/modules')->assertOk()->assertContract()->json('data'));
    expect($modules['fx_ledger'])->toMatchArray(['state' => 'unavailable', 'reason' => 'plan', 'enabled' => false])
        ->and($modules['fx_home']['state'])->toBe('enabled')
        ->and($modules['fx_projects']['state'])->toBe('available');

    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])
        ->assertApiError(422, 'module_unavailable')->assertJsonPath('error.details.reason', 'plan');
    // fx_projects is in the plan, but the module it requires is not.
    $client->patchJson('/api/v1/modules/fx_projects', ['enabled' => true])
        ->assertApiError(422, 'module_unavailable')->assertJsonPath('error.details', ['module' => 'fx_ledger', 'reason' => 'plan']);
    // What was on before the plan changed is blocked, and nothing was deleted.
    $client->getJson('/api/v1/_test/ledger')->assertApiError(403, 'module_disabled');
    Tenants::within($workspace, fn () => expect(WorkspaceModule::query()->where('module_key', 'fx_ledger')->sole()->enabled)->toBeTrue());

    // Back on a plan that has it, it is on again as the workspace left it.
    Features::plan($workspace);
    $client->getJson('/api/v1/_test/ledger')->assertOk();
});

it('lets only those who manage features switch them', function (string $role) {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, $role);
    $client = Tenants::as($this, $user, $workspace);

    $client->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])->assertApiError(403, 'forbidden')->assertContract();
    $client->getJson('/api/v1/modules')->assertOk();
    $client->getJson('/api/v1/_test/ledger')->assertApiError(403, 'module_disabled');
})->with([Role::MEMBER, Role::VIEWER]);

it('lets an admin switch modules', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);

    Tenants::as($this, $admin, $workspace)->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])->assertOk();

    Tenants::within($workspace, fn () => expect(WorkspaceModule::query()->sole()->enabled_by)->toBe($admin->id));
});

it('hides the features page from a role without the permission', function () {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Clerk', ['fx_ledger.view']);
    $clerk = Tenants::member($workspace, $role);

    Tenants::as($this, $clerk, $workspace)->getJson('/api/v1/modules')->assertApiError(403, 'forbidden')->assertContract();
    Tenants::as($this, $clerk, $workspace)->getJson('/api/v1/usage')->assertApiError(403, 'forbidden')->assertContract();
});

it('keeps the modules of two workspaces apart', function () {
    $first = Tenants::workspace();
    $second = Tenants::workspace();
    Tenants::member($second, Role::ADMIN, $first->owner);

    Tenants::as($this, $first->owner, $first)->patchJson('/api/v1/modules/fx_ledger', ['enabled' => true])->assertOk();

    $inSecond = Tenants::as($this, $first->owner, $second);
    expect(fixtureModules($inSecond->getJson('/api/v1/modules')->json('data'))['fx_ledger']['enabled'])->toBeFalse();
    $inSecond->getJson('/api/v1/_test/ledger')->assertApiError(403, 'module_disabled');
    Tenants::within($second, fn () => expect(WorkspaceModule::query()->count())->toBe(0));

    // A stranger cannot reach the first workspace's modules at all.
    $stranger = $second->owner;
    Tenants::as($this, $stranger, $first)->getJson('/api/v1/modules')->assertApiError(403, 'workspace_forbidden');
    Tenants::as($this, $stranger, $first)->patchJson('/api/v1/modules/fx_ledger', ['enabled' => false])->assertApiError(403, 'workspace_forbidden');
    Tenants::as($this, $first->owner, $first)->getJson('/api/v1/_test/ledger')->assertOk();
});

it('needs a signed-in user and a workspace', function () {
    $this->getJson('/api/v1/modules')->assertApiError(401, 'unauthenticated')->assertContract();
    $this->getJson('/api/v1/me/capabilities')->assertApiError(401, 'unauthenticated')->assertContract();
    $this->getJson('/api/v1/usage')->assertApiError(401, 'unauthenticated')->assertContract();
    $this->putJson('/api/v1/me/ui-prefs', [])->assertApiError(401, 'unauthenticated')->assertContract();
});

it('locks the workspace and reads the modules again, so two switches at once take turns', function (string $change) {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_ledger');

    Tenants::within($workspace, function () use ($change): void {
        // Known from before the lock, as in a request that waited for its turn.
        app(WorkspaceEntitlements::class)->switchedOn('fx_ledger');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $change === 'on' ? app(SwitchModule::class)->enable('fx_projects') : app(SwitchModule::class)->disable('fx_ledger');

        $lock = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "workspaces"') && str_ends_with($sql, 'for update')));
        $reads = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "workspace_modules"')));
        expect($lock)->not->toBeNull()->toBeLessThan($reads[0]);
    });
})->with(['on', 'off']);
