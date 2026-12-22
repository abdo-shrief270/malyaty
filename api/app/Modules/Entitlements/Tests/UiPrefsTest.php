<?php

use App\Modules\Entitlements\Models\UserUiPrefs;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => registerFixtureModules());

it('starts with nothing arranged', function () {
    $workspace = Tenants::workspace();

    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/ui-prefs')->assertOk()->assertContract()->assertExactJson(['data' => [
        'hidden_modules' => [], 'dashboard_layout' => ['order' => [], 'hidden' => []], 'nav_order' => [], 'quick_actions' => [],
    ]]);
    Tenants::within($workspace, fn () => expect(UserUiPrefs::query()->count())->toBe(0));
});

it('replaces the arrangement, also for a viewer', function () {
    $workspace = Tenants::workspace();
    $viewer = Tenants::member($workspace, Role::VIEWER);
    $client = Tenants::as($this, $viewer, $workspace);

    $prefs = [
        'hidden_modules' => ['fx_projects', 'fx_ledger', 'fx_projects'],
        'dashboard_layout' => ['order' => ['ledger_total', 'balance'], 'hidden' => ['projects_open']],
        'nav_order' => ['ledger', 'home'],
        'quick_actions' => ['ledger.add'],
    ];
    $client->putJson('/api/v1/me/ui-prefs', $prefs)->assertOk()->assertContract()
        ->assertExactJson(['data' => [...$prefs, 'hidden_modules' => ['fx_projects', 'fx_ledger']]]);
    $client->getJson('/api/v1/me/ui-prefs')->assertOk()->assertJsonPath('data.nav_order', ['ledger', 'home']);

    // What a later request leaves out goes back to the default.
    $client->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['home']])->assertOk()->assertContract()->assertExactJson(['data' => [
        'hidden_modules' => [], 'dashboard_layout' => ['order' => [], 'hidden' => []], 'nav_order' => ['home'], 'quick_actions' => [],
    ]]);

    Tenants::within($workspace, function () use ($viewer) {
        expect(UserUiPrefs::query()->sole()->user_id)->toBe($viewer->id);
        $logs = ActivityLog::query()->where('action', 'ui_prefs.updated')->orderBy('id')->get();
        // The log says that it changed, not how the member arranged their own screen.
        expect($logs)->toHaveCount(2)
            ->and($logs[0]->user_id)->toBe($viewer->id)
            ->and($logs[0]->changes['changed'])->toEqualCanonicalizing(['hidden_modules', 'dashboard_layout', 'nav_order', 'quick_actions']);
    });

    // Saving the same again writes nothing.
    $client->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['home']])->assertOk();
    Tenants::within($workspace, fn () => expect(ActivityLog::query()->where('action', 'ui_prefs.updated')->count())->toBe(2));
});

it('refuses what cannot be hidden or is not a list of keys', function (array $body, array $fields) {
    $workspace = Tenants::workspace();

    Tenants::as($this, $workspace->owner, $workspace)->putJson('/api/v1/me/ui-prefs', $body)->assertValidationFailed($fields)->assertContract();
    Tenants::within($workspace, fn () => expect(UserUiPrefs::query()->count())->toBe(0));
})->with([
    'a core module' => [['hidden_modules' => ['fx_home']], ['hidden_modules']],
    'a platform module' => [['hidden_modules' => ['tenancy']], ['hidden_modules']],
    'a module that does not exist' => [['hidden_modules' => ['fx_ledger', 'nothing_here']], ['hidden_modules']],
    'not a list' => [['hidden_modules' => 'fx_ledger', 'nav_order' => 'home'], ['hidden_modules', 'nav_order']],
    'keys that are not keys' => [['nav_order' => ['<script>'], 'quick_actions' => [str_repeat('a', 65)]], ['nav_order.0', 'quick_actions.0']],
    'a layout with unknown parts' => [['dashboard_layout' => ['order' => [], 'columns' => 3]], ['dashboard_layout']],
    'a layout that is not lists' => [['dashboard_layout' => ['order' => 'balance', 'hidden' => [5]]], ['dashboard_layout.order', 'dashboard_layout.hidden.0']],
]);

it('keeps the arrangement per member and per workspace', function () {
    $first = Tenants::workspace();
    $second = Tenants::workspace();
    $user = Tenants::member($first, Role::MEMBER);
    Tenants::member($second, Role::MEMBER, $user);

    Tenants::as($this, $user, $first)->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['ledger']])->assertOk();
    Tenants::as($this, $first->owner, $first)->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['projects']])->assertOk();

    Tenants::as($this, $user, $first)->getJson('/api/v1/me/ui-prefs')->assertJsonPath('data.nav_order', ['ledger']);
    Tenants::as($this, $first->owner, $first)->getJson('/api/v1/me/ui-prefs')->assertJsonPath('data.nav_order', ['projects']);
    Tenants::as($this, $user, $second)->getJson('/api/v1/me/ui-prefs')->assertJsonPath('data.nav_order', []);

    Tenants::as($this, $second->owner, $first)->getJson('/api/v1/me/ui-prefs')->assertApiError(403, 'workspace_forbidden')->assertContract();
    Tenants::as($this, $second->owner, $first)->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['x']])->assertApiError(403, 'workspace_forbidden');
    Tenants::within($first, fn () => expect(UserUiPrefs::query()->count())->toBe(2));
    Tenants::within($second, fn () => expect(UserUiPrefs::query()->count())->toBe(0));
});
