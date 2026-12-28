<?php

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Kernel\Tenancy\NoWorkspaceBound;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Str;

it('records who did what to which row, in the bound workspace', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);

    $log = Tenants::within($workspace, function () use ($workspace) {
        $workspace->name = 'Renamed';

        return app(ActivityLogger::class)->record('workspace.updated', $workspace, ActivityLogger::changes($workspace));
    }, as: $admin);

    expect($log->workspace_id)->toBe($workspace->id)
        ->and($log->user_id)->toBe($admin->id)
        ->and($log->action)->toBe('workspace.updated')
        ->and($log->subject_type)->toBe($workspace->getMorphClass())
        ->and($log->subject_id)->toBe($workspace->id)
        ->and($log->changes)->toEqual(['name' => ['old' => 'Test workspace', 'new' => 'Renamed']])
        ->and($log->created_at)->not->toBeNull();
});

it('leaves out who did it when that is private, and keeps the marker of support', function () {
    $workspace = Tenants::workspace();
    [$admin, $support] = [Tenants::member($workspace, Role::ADMIN), User::factory()->create()];
    $record = fn (bool $withoutActor, ?string $userId = null) => Tenants::within($workspace, fn () => app(ActivityLogger::class)
        ->record('workspace.updated', $workspace, ['name' => 'x'], $userId, withoutActor: $withoutActor)->refresh(), as: $admin);
    $actor = ['user_id', 'ip', 'user_agent', 'impersonated_by', 'impersonation_id'];

    expect($record(false)->only(['user_id', 'ip']))->toBe(['user_id' => $admin->id, 'ip' => '127.0.0.1'])
        ->and($record(true)->only($actor))->toBe(array_fill_keys($actor, null))
        ->and($record(true, $admin->id)->user_id)->toBeNull();
    $this->actingAs($workspace->owner);
    app(ImpersonationContext::class)->begin($support->id, $id = strtolower((string) Str::ulid()));
    expect($record(true)->only($actor))->toBe(['user_id' => null, 'ip' => null, 'user_agent' => null, 'impersonated_by' => $support->id, 'impersonation_id' => $id]);
    app(ImpersonationContext::class)->forget();

    $entries = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/activity?filter[action]=workspace.updated')->assertOk()->assertContract()->json('data');
    expect(array_map(fn (array $entry) => [$entry['user']['id'] ?? null, $entry['via_support']], $entries))->toBe([[null, true], [null, false], [null, false], [$admin->id, false]]);
});

it('never writes secrets or timestamps into the changes', function () {
    $user = User::factory()->create();
    $user->forceFill(['name' => 'New', 'password' => 'secret-password', 'remember_token' => 'abc', 'two_factor_secret' => 'JBSWY3DP', 'updated_at' => now()->addDay()]);

    expect(ActivityLogger::changes($user))->toHaveKeys(['name'])
        ->not->toHaveKeys(['password', 'remember_token', 'two_factor_secret', 'updated_at']);

    $workspace = Tenants::workspace();
    $member = Tenants::within($workspace, fn () => WorkspaceMember::query()->sole());
    $member->invite_token = 'a-token';
    expect(ActivityLogger::changes($member))->toBe([]);
});

it('cannot write the log outside a workspace', function () {
    $workspace = Tenants::workspace();

    expect(fn () => app(ActivityLogger::class)->record('workspace.updated', $workspace))->toThrow(NoWorkspaceBound::class);
});

it('lists the activity of this workspace, newest first, with who did it', function () {
    $workspace = Tenants::workspace(User::factory()->create(['name' => 'Mona']), ['name' => 'Studio']);
    Tenants::workspace(User::factory()->create(['name' => 'Elsewhere']));
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $client->patchJson("/api/v1/workspaces/{$workspace->id}", ['name' => 'Renamed'])->assertOk();

    // Other modules log what they do when a workspace is created, so this looks at the workspace's own entries.
    $own = '/api/v1/activity?filter[subject_id]='.$workspace->id;
    $response = $client->getJson($own)->assertOk()->assertContract();

    expect($response->json('data.*.action'))->toBe(['workspace.updated', 'workspace.created'])
        ->and($response->json('data.0.user'))->toBe(['id' => $workspace->owner_id, 'name' => 'Mona'])
        ->and($response->json('data.0.subject_id'))->toBe($workspace->id)
        ->and($response->json('data.0.changes.name'))->toEqual(['old' => 'Studio', 'new' => 'Renamed'])
        ->and($response->json('data.1.changes'))->toBe([])
        ->and($response->json('data.0'))->not->toHaveKeys(['ip', 'user_agent', 'user_name'])
        ->and($response->json('meta.next_cursor'))->toBeNull();

    $page = $client->getJson($own.'&limit=1')->assertOk()->assertContract();
    expect($page->json('data.*.action'))->toBe(['workspace.updated']);
    expect($client->getJson($own.'&limit=1&cursor='.$page->json('meta.next_cursor'))->json('data.*.action'))->toBe(['workspace.created']);
});

it('filters the activity', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);
    Tenants::as($this, $admin, $workspace)->patchJson("/api/v1/workspaces/{$workspace->id}", ['name' => 'Renamed'])->assertOk();
    $role = Tenants::role($workspace, 'Helper', []);
    $client = Tenants::as($this, $workspace->owner, $workspace);

    expect($client->getJson("/api/v1/activity?filter[user_id]={$admin->id}")->json('data.*.action'))->toBe(['workspace.updated'])
        ->and($client->getJson('/api/v1/activity?filter[action]=role.created')->json('data.*.subject_id'))->toBe([$role->id])
        ->and($client->getJson("/api/v1/activity?filter[subject_id]={$workspace->id}")->json('data.*.action'))->toBe(['workspace.updated', 'workspace.created'])
        ->and($client->getJson('/api/v1/activity?filter[subject_type]='.urlencode($role->getMorphClass()))->json('data.*.action'))->toBe(['role.created']);

    $client->getJson('/api/v1/activity?limit=500')->assertValidationFailed(['limit'])->assertContract();
});

it('answers malformed text in a filter with a validation error', function (string $query, string $field) {
    $workspace = Tenants::workspace();

    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/activity?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    ['filter[action]=%FF', 'filter.action'],
    ['filter[user_id]=%C3%28', 'filter.user_id'],
    ['filter[subject_id]=a%00b', 'filter.subject_id'],
]);

it('shows the activity only to those who manage the workspace', function (string $role) {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, $role);

    Tenants::as($this, $user, $workspace)->getJson('/api/v1/activity')->assertApiError(403, 'forbidden')->assertContract();
})->with([Role::MEMBER, Role::VIEWER]);

it('keeps the log of a workspace when the user who acted is deleted', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);
    Tenants::as($this, $admin, $workspace)->patchJson("/api/v1/workspaces/{$workspace->id}", ['name' => 'Renamed'])->assertOk();

    $admin->forceDelete();

    $log = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'workspace.updated')->sole());
    expect($log->user_id)->toBeNull();
    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/activity?filter[action]=workspace.updated')
        ->assertOk()->assertContract()->assertJsonPath('data.0.user', null);
});

it('keeps what happens to a private row out of everybody else\'s log', function () {
    TenantFixtureTable::create();
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);

    Tenants::within($workspace, function () use ($admin) {
        $private = Note::query()->create(['title' => 'Savings', 'visibility' => 'private', 'owner_user_id' => $admin->id]);
        $shared = Note::query()->create(['title' => 'Rent']);
        $orphan = Note::query()->create(['title' => 'Nobody', 'visibility' => 'private']);
        app(ActivityLogger::class)->record('note.created', $private, ['title' => 'Savings']);
        app(ActivityLogger::class)->record('note.created', $shared, ['title' => 'Rent']);
        app(ActivityLogger::class)->record('note.created', $orphan, ['title' => 'Nobody']);
    }, as: $admin);

    $titles = fn (User $user) => Tenants::as($this, $user, $workspace)
        ->getJson('/api/v1/activity?filter[action]=note.created')->assertOk()->assertContract()->collect('data')->pluck('changes.title')->sort()->values()->all();

    // The owner of the workspace manages everything in it, and still does not read a member's private rows.
    expect($titles($workspace->owner))->toBe(['Rent'])
        ->and($titles($admin))->toBe(['Rent', 'Savings']);
});
