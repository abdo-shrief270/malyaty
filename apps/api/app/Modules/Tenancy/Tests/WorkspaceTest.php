<?php

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Events\WorkspaceCreated;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Event;

it('creates a workspace with its creator as the owner', function () {
    Event::fake([WorkspaceCreated::class]);
    $user = User::factory()->create(['display_currency' => 'USD', 'timezone' => 'Asia/Riyadh', 'locale' => 'ar']);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/workspaces', ['type' => 'business', 'name' => 'Studio'])
        ->assertCreated()->assertContract();

    $response->assertJsonPath('data.type', 'business')
        ->assertJsonPath('data.name', 'Studio')
        ->assertJsonPath('data.owner_id', $user->id)
        // What the request leaves out comes from the user.
        ->assertJsonPath('data.base_currency', 'USD')
        ->assertJsonPath('data.timezone', 'Asia/Riyadh')
        ->assertJsonPath('data.locale', 'ar')
        ->assertJsonPath('data.country', 'EG')
        ->assertJsonPath('data.budget_mode', 'none')
        ->assertJsonPath('data.role.key', 'owner');

    $workspace = Workspace::query()->findOrFail($response->json('data.id'));
    Tenants::within($workspace, function () use ($user, $workspace) {
        $member = WorkspaceMember::query()->sole();
        expect($member->user_id)->toBe($user->id)->and($member->status)->toBe('active')->and($member->role->key)->toBe('owner');

        $log = ActivityLog::query()->sole();
        expect($log->action)->toBe('workspace.created')->and($log->user_id)->toBe($user->id)->and($log->subject_id)->toBe($workspace->id);
    });
    expect($user->refresh()->last_workspace_id)->toBe($workspace->id);
    Event::assertDispatched(WorkspaceCreated::class, fn (WorkspaceCreated $event) => $event->workspace->is($workspace));
});

it('takes the settings the request gives', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/workspaces', [
        'type' => 'personal', 'name' => 'Home', 'base_currency' => 'SAR', 'country' => 'SA', 'timezone' => 'Asia/Riyadh', 'locale' => 'ar',
    ])->assertCreated()->assertContract()
        ->assertJsonPath('data.base_currency', 'SAR')->assertJsonPath('data.country', 'SA')
        ->assertJsonPath('data.timezone', 'Asia/Riyadh')->assertJsonPath('data.locale', 'ar');
});

it('knows who the workspace is for', function (array $body, string $persona) {
    $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/api/v1/workspaces', ['name' => 'Mine', ...$body])
        ->assertCreated()->assertContract()->assertJsonPath('data.persona', $persona);
})->with([
    'a freelancer' => [['type' => 'personal', 'persona' => 'freelancer'], 'freelancer'],
    'nobody said, personal' => [['type' => 'personal'], 'essentials'],
    'nobody said, business' => [['type' => 'business', 'persona' => null], 'business'],
]);

it('changes who the workspace is for within its type', function () {
    $workspace = Tenants::workspace();
    $company = Tenants::workspace(null, ['type' => 'business']);
    $patch = fn (Workspace $of, string $persona, ?User $user = null) => Tenants::as($this, $user ?? $of->owner, $of)->patchJson("/api/v1/workspaces/{$of->id}", ['persona' => $persona]);

    $patch($workspace, 'freelancer')->assertOk()->assertContract()->assertJsonPath('data.persona', 'freelancer')->assertJsonPath('data.type', 'personal');
    Tenants::within($workspace, fn () => expect(ActivityLog::query()->where('action', 'workspace.updated')->count())->toBe(1));

    $patch($workspace, 'business')->assertValidationFailed(['persona'])->assertContract();
    $patch($company, 'freelancer')->assertValidationFailed(['persona'])->assertContract();
    $patch($workspace, 'essentials', Tenants::member($workspace, Role::VIEWER))->assertApiError(403, 'forbidden');
    expect($workspace->refresh()->persona)->toBe('freelancer')->and($company->refresh()->persona)->toBe('business');
});

it('undoes the workspace when setting it up fails', function () {
    Event::listen(WorkspaceCreated::class, fn () => throw new RuntimeException('no plan'));
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/workspaces', ['type' => 'personal', 'name' => 'Home'])->assertStatus(500);

    expect(Workspace::query()->count())->toBe(0);
});

it('refuses a bad workspace', function (array $change, string $field) {
    $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson('/api/v1/workspaces', [...['type' => 'personal', 'name' => 'Home'], ...$change])
        ->assertValidationFailed([$field])->assertContract();
})->with([
    'unknown type' => [['type' => 'family'], 'type'],
    'a persona of the other type' => [['persona' => 'business'], 'persona'],
    'a type that is a list' => [['type' => ['personal'], 'persona' => 'freelancer'], 'type'],
    'a persona without a known type' => [['type' => 'family', 'persona' => 'freelancer'], 'persona'],
    'no name' => [['name' => ''], 'name'],
    'bad currency' => [['base_currency' => 'egp'], 'base_currency'],
    'bad country' => [['country' => 'Egypt'], 'country'],
    'bad timezone' => [['timezone' => 'Cairo'], 'timezone'],
    'unknown language' => [['locale' => 'fr'], 'locale'],
]);

it('needs a sign-in', function (string $method, string $uri) {
    $this->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();
})->with([
    ['GET', '/api/v1/me/workspaces'],
    ['GET', '/api/v1/workspaces'],
    ['POST', '/api/v1/workspaces'],
    ['GET', '/api/v1/workspaces/01jabcdefghjkmnpqrstvwxyz0'],
    ['GET', '/api/v1/members'],
    ['GET', '/api/v1/roles'],
    ['GET', '/api/v1/permissions'],
    ['GET', '/api/v1/activity'],
    ['POST', '/api/v1/invites/some-token/accept'],
]);

it('lists the workspaces a user is an active member of, with the role in each', function () {
    $user = User::factory()->create();
    $own = Tenants::workspace($user, ['name' => 'Mine']);
    $shared = Tenants::workspace(null, ['name' => 'Shared', 'type' => 'business']);
    Tenants::member($shared, Role::VIEWER, $user);
    $suspended = Tenants::workspace(null, ['name' => 'Suspended']);
    Tenants::member($suspended, Role::MEMBER, $user);
    Tenants::within($suspended, fn () => WorkspaceMember::query()->where('user_id', $user->id)->update(['status' => 'suspended']));
    $closed = Tenants::workspace(null, ['name' => 'Closed']);
    Tenants::member($closed, Role::MEMBER, $user);
    $closed->delete();
    Tenants::workspace(null, ['name' => 'Somebody else']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/me/workspaces')->assertOk()->assertContract();

    expect($response->json('data.*.name'))->toBe(['Mine', 'Shared'])
        ->and($response->json('data.*.role.key'))->toBe(['owner', 'viewer']);
    expect($this->getJson('/api/v1/workspaces')->assertOk()->assertContract()->json('data.*.id'))->toBe([$own->id, $shared->id]);
});

it('shows the workspace of the header', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Studio']);
    $viewer = Tenants::member($workspace, Role::VIEWER);

    Tenants::as($this, $viewer, $workspace)->getJson("/api/v1/workspaces/{$workspace->id}")
        ->assertOk()->assertContract()
        ->assertJsonPath('data.name', 'Studio')->assertJsonPath('data.role.key', 'viewer')->assertJsonPath('data.role.name', 'Viewer');

    $this->withHeader('Accept-Language', 'ar')->getJson("/api/v1/workspaces/{$workspace->id}")->assertJsonPath('data.role.name', 'مشاهد');
});

it('never takes the workspace from the path', function () {
    $user = User::factory()->create();
    $mine = Tenants::workspace($user);
    $alsoMine = Tenants::workspace($user);
    $theirs = Tenants::workspace();

    // The header says one workspace, the path another: even one the user owns is not found.
    Tenants::as($this, $user, $mine)->getJson("/api/v1/workspaces/{$alsoMine->id}")->assertApiError(404, 'not_found')->assertContract();
    $this->patchJson("/api/v1/workspaces/{$theirs->id}", ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    $this->deleteJson("/api/v1/workspaces/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();

    expect($theirs->refresh()->name)->toBe('Test workspace')->and($theirs->trashed())->toBeFalse();
});

it('updates the workspace and logs what changed', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Old']);
    $admin = Tenants::member($workspace, Role::ADMIN);

    Tenants::as($this, $admin, $workspace)->patchJson("/api/v1/workspaces/{$workspace->id}", [
        'name' => 'New', 'country' => 'SA', 'timezone' => 'Asia/Riyadh', 'locale' => 'ar',
    ])->assertOk()->assertContract()
        ->assertJsonPath('data.name', 'New')->assertJsonPath('data.country', 'SA')->assertJsonPath('data.role.key', 'admin');

    $log = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'workspace.updated')->sole());
    expect($log->user_id)->toBe($admin->id)
        ->and($log->changes['name'])->toEqual(['old' => 'Old', 'new' => 'New'])
        ->and($log->changes)->toHaveKeys(['country', 'timezone', 'locale']);
});

it('refuses to change the base currency, the type, the budget mode, or to a bad value', function () {
    $workspace = Tenants::workspace();

    // The budget mode belongs to the budgets module, which has rules for switching it.
    Tenants::as($this, $workspace->owner, $workspace)
        ->patchJson("/api/v1/workspaces/{$workspace->id}", ['base_currency' => 'USD', 'type' => 'business', 'budget_mode' => 'envelope', 'timezone' => 'Nowhere', 'country' => 'QQ'])
        ->assertValidationFailed(['base_currency', 'type', 'budget_mode', 'timezone', 'country'])->assertContract();

    expect($workspace->refresh()->base_currency)->toBe('EGP')->and($workspace->type)->toBe('personal')->and($workspace->budget_mode)->toBe('none');
});

it('takes only real currencies and countries for a new workspace', function (array $body, string $field) {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/workspaces', ['type' => 'personal', 'name' => 'Home', ...$body])
        ->assertValidationFailed([$field])->assertContract();
})->with([
    'a code that only looks like a currency' => [['base_currency' => 'ZZZ'], 'base_currency'],
    'the code for no currency' => [['base_currency' => 'XXX'], 'base_currency'],
    'lower case' => [['base_currency' => 'egp'], 'base_currency'],
    'a code that only looks like a country' => [['country' => 'QQ'], 'country'],
    'the unknown region' => [['country' => 'ZZ'], 'country'],
]);

it('lets only those who manage the workspace change it', function (string $role, int $status) {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, $role);

    $response = Tenants::as($this, $user, $workspace)->patchJson("/api/v1/workspaces/{$workspace->id}", ['name' => 'Changed'])->assertStatus($status)->assertContract();
    if ($status === 403) {
        $response->assertApiError(403, 'forbidden');
        expect($workspace->refresh()->name)->toBe('Test workspace');
    }
})->with([
    'admin' => [Role::ADMIN, 200],
    'member' => [Role::MEMBER, 403],
    'viewer' => [Role::VIEWER, 403],
]);

it('lets only the owner close the workspace', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);
    $owner = $workspace->owner;

    Tenants::as($this, $admin, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertApiError(403, 'forbidden')->assertContract();
    expect($workspace->refresh()->trashed())->toBeFalse();

    Tenants::as($this, $owner, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertNoContent()->assertContract();

    expect($workspace->refresh()->trashed())->toBeTrue()
        ->and($owner->refresh()->last_workspace_id)->toBeNull();
    // Closed for everybody, the owner included.
    $this->getJson("/api/v1/workspaces/{$workspace->id}")->assertApiError(403, 'workspace_forbidden');
    $this->getJson('/api/v1/me/workspaces')->assertJsonCount(0, 'data');
});

it('asks an owner with two-factor authentication to confirm it before closing the workspace', function () {
    $owner = User::factory()->withTwoFactor()->create();
    $workspace = Tenants::workspace($owner);

    Tenants::as($this, $owner, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertApiError(403, 'two_factor_required')->assertContract();

    expect($workspace->refresh()->trashed())->toBeFalse();
});
