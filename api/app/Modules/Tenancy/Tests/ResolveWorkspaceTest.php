<?php

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Http\Middleware\EnsureModuleEnabled;
use App\Modules\Kernel\Http\Middleware\Idempotent;
use App\Modules\Kernel\Tenancy\NoWorkspaceBound;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

final class TenancyProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable, WorkspaceAware;

    /** @var array<int, array{string|null, int}> */
    public static array $seen = [];

    public function __construct()
    {
        $this->captureWorkspace();
    }

    public function handle(WorkspaceContext $context): void
    {
        self::$seen[] = [$context->id(), WorkspaceMember::query()->count()];
    }
}

beforeEach(function () {
    Route::middleware(['api', 'tenant'])->get('/api/v1/_test/whoami', function (WorkspaceContext $context) {
        return response()->json([
            'workspace' => $context->id(),
            'type' => $context->requireWorkspace()->workspaceType(),
            'user' => $context->userId(),
            'role' => $context->role(),
            // Only this module's keys, so the test does not change with every module that is added.
            'permissions' => array_values(array_filter($context->permissions(), fn (string $key) => str_starts_with($key, 'tenancy.'))),
            'setting' => DB::scalar("select current_setting('app.workspace_id', true)"),
            'gate' => Gate::allows('tenancy.manage'),
        ]);
    });
});

it('binds the workspace after authentication and before everything that reads it', function () {
    $order = array_flip(app('router')->middlewarePriority);

    expect($order[ResolveWorkspace::class])->toBeGreaterThan($order[AuthenticatesRequests::class])
        ->and($order[ResolveWorkspace::class])->toBeLessThan($order[EnsureModuleEnabled::class])
        ->and($order[ResolveWorkspace::class])->toBeLessThan($order[Idempotent::class])
        ->and($order[ResolveWorkspace::class])->toBeLessThan($order[SubstituteBindings::class])
        ->and($order[ResolveWorkspace::class])->toBeLessThan($order[Authorize::class]);
});

it('binds the workspace of the header with the member\'s role and permissions', function () {
    $workspace = Tenants::workspace(null, ['type' => 'business']);
    $viewer = Tenants::member($workspace, Role::VIEWER);

    Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/_test/whoami')->assertOk()->assertExactJson([
        'workspace' => $workspace->id,
        'type' => 'business',
        'user' => $viewer->id,
        'role' => 'viewer',
        'permissions' => ['tenancy.view'],
        'setting' => $workspace->id,
        'gate' => false,
    ]);

    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/_test/whoami')
        ->assertJsonPath('role', 'owner')->assertJsonPath('gate', true)
        ->assertJsonPath('permissions', ['tenancy.view', 'tenancy.manage', 'tenancy.delete']);
});

it('drops the binding and the connection setting when the request is done', function () {
    $workspace = Tenants::workspace();

    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/_test/whoami')->assertOk();

    expect(app(WorkspaceContext::class)->isBound())->toBeFalse()
        ->and(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('')
        ->and(fn () => WorkspaceMember::query()->count())->toThrow(NoWorkspaceBound::class);
});

it('drops the binding when the request fails too', function () {
    Route::middleware(['api', 'tenant'])->get('/api/v1/_test/crash', fn () => throw new RuntimeException('boom'));
    $workspace = Tenants::workspace();

    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/_test/crash')->assertStatus(500);

    expect(app(WorkspaceContext::class)->isBound())->toBeFalse()
        ->and(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('');
});

it('answers 403 workspace_forbidden without saying why', function (Closure $setup) {
    $user = User::factory()->create();
    $header = $setup($user);

    $test = $this->actingAs($user, 'sanctum');
    if ($header !== null) {
        $test->withHeader('X-Workspace-Id', $header);
    }

    $response = $test->getJson('/api/v1/_test/whoami')->assertApiError(403, 'workspace_forbidden');
    expect($response->json('error.details'))->toBe([]);
    $test->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden')->assertContract();
})->with([
    'no header' => [fn (User $user) => null],
    'not an id' => [fn (User $user) => "' or 1=1 --"],
    'unknown workspace' => [fn (User $user) => '01jabcdefghjkmnpqrstvwxyz0'],
    'not a member' => [fn (User $user) => Tenants::workspace()->id],
    'suspended' => [function (User $user) {
        $workspace = Tenants::workspace();
        Tenants::member($workspace, Role::ADMIN, $user);
        Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $user->id)->update(['status' => 'suspended']));

        return $workspace->id;
    }],
    'only invited' => [function (User $user) {
        $workspace = Tenants::workspace();
        Tenants::within($workspace, fn () => WorkspaceMember::query()->create([
            'role_id' => Role::system(Role::ADMIN)->id, 'status' => 'invited', 'invited_email' => $user->email,
        ]));

        return $workspace->id;
    }],
    'closed workspace' => [function (User $user) {
        $workspace = Tenants::workspace($user);
        $workspace->delete();

        return $workspace->id;
    }],
]);

it('ignores a workspace named anywhere but the header', function () {
    $user = User::factory()->create();
    $mine = Tenants::workspace($user);
    $theirs = Tenants::workspace();

    Tenants::as($this, $user, $mine)
        ->json('GET', "/api/v1/_test/whoami?workspace_id={$theirs->id}", ['workspace_id' => $theirs->id, 'X-Workspace-Id' => $theirs->id])
        ->assertOk()->assertJsonPath('workspace', $mine->id)->assertJsonPath('setting', $mine->id);
});

it('remembers the workspace the user opened last', function () {
    $user = User::factory()->create();
    $first = Tenants::workspace($user);
    $second = Tenants::workspace($user);
    expect($user->refresh()->last_workspace_id)->toBe($first->id);

    Tenants::as($this, $user, $second)->getJson('/api/v1/_test/whoami')->assertOk();

    expect($user->refresh()->last_workspace_id)->toBe($second->id);
});

it('answers permission keys through the gate, and only inside a workspace', function () {
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace, Role::MEMBER);

    Tenants::within($workspace, function () use ($member) {
        expect($member->can('tenancy.view'))->toBeTrue()
            ->and($member->can('tenancy.manage'))->toBeFalse()
            ->and($member->can('tenancy.delete'))->toBeFalse();
    }, as: $member);

    // No workspace bound: no permission holds.
    expect($member->can('tenancy.view'))->toBeFalse();
});

it('binds the workspace a queue job was dispatched in', function () {
    TenancyProbeJob::$seen = [];
    $first = Tenants::workspace();
    Tenants::member($first);
    $second = Tenants::workspace();

    Tenants::within($first, fn () => TenancyProbeJob::dispatch());
    Tenants::within($second, fn () => TenancyProbeJob::dispatch());

    expect(TenancyProbeJob::$seen)->toBe([[$first->id, 2], [$second->id, 1]])
        ->and(app(WorkspaceContext::class)->isBound())->toBeFalse();
});

it('skips a queue job whose workspace is gone', function () {
    TenancyProbeJob::$seen = [];
    $workspace = Tenants::workspace();
    $job = Tenants::within($workspace, fn () => new TenancyProbeJob);
    Workspace::query()->whereKey($workspace->id)->forceDelete();

    dispatch($job);

    expect(TenancyProbeJob::$seen)->toBe([]);
});
