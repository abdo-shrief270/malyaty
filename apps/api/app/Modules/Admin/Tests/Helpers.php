<?php

use App\Modules\Admin\Actions\GrantSuperAdmin;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Auth;
use Pest\TestSuite;
use Tests\TestCase;

function adminTest(): TestCase
{
    $test = TestSuite::getInstance()->test;
    assert($test instanceof TestCase);

    return $test;
}

/**
 * The test client for one more request from the web app: same site, cookie session. Laravel keeps the guards, and
 * the user they resolved, between the requests of one test; a real request starts without them, so every request
 * here does too. The session itself stays, as the cookie would keep it.
 */
function panel(): TestCase
{
    Auth::forgetGuards();

    return adminTest()->withHeader('Origin', 'http://localhost:3000');
}

/** Forgets the session, the headers and the signed-in user: the next request is somebody new. */
function adminNewVisitor(): TestCase
{
    Auth::forgetGuards();
    app('session')->flush();
    app('session')->regenerate();

    return adminTest()->flushHeaders();
}

/** A super-admin, made the only way there is: through the action behind `admin:grant`. */
function superAdmin(?User $user = null): User
{
    $user ??= User::factory()->create();
    app(GrantSuperAdmin::class)->handle($user);

    return $user->refresh();
}

/** Signs the user in to the web app in a session of their own, through the real sign-in, second factor included. */
function signInToWeb(User $user): User
{
    adminNewVisitor();
    $login = panel()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    if ($login->json('data.two_factor_required')) {
        panel()->postJson('/api/v1/auth/2fa/challenge', [
            'challenge' => $login->json('data.challenge'),
            'code' => Totp::at((string) $user->two_factor_secret, time()),
        ])->assertOk();
    }

    return $user;
}

/** The test client signed in to the web app as a super-admin: a new one, or the given user made one. */
function asSuperAdmin(?User $admin = null): User
{
    return signInToWeb(superAdmin($admin));
}

/** A device token of the user, as the mobile app gets one. */
function deviceTokenOf(User $user): string
{
    Auth::forgetGuards();

    return adminTest()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android',
    ])->assertOk()->json('data.token');
}

/**
 * Feature modules that exist only for these tests, beside the real modules:
 *
 *   fx_home      core: always on
 *   fx_ledger    can be switched on and off
 *   fx_projects  requires fx_ledger
 *   fx_custody   business workspaces only
 */
function registerAdminFixtureModules(): void
{
    $manifest = fn (array $data): Manifest => Manifest::fromArray($data, __DIR__, 'App\\Modules\\Admin\\Tests');

    Features::register(
        $manifest(['key' => 'fx_home', 'core' => true, 'permissions' => ['fx_home.view']]),
        $manifest([
            'key' => 'fx_ledger',
            'permissions' => ['fx_ledger.view'],
            'nav' => [['key' => 'ledger', 'route' => '/app/ledger', 'icon' => 'book', 'order' => 20, 'permission' => 'fx_ledger.view']],
        ]),
        $manifest(['key' => 'fx_projects', 'requires' => ['fx_ledger'], 'permissions' => ['fx_projects.view']]),
        $manifest(['key' => 'fx_custody', 'workspace_types' => ['business'], 'permissions' => ['fx_custody.view']]),
    );
}

/**
 * What `GET /me/capabilities` answers a member of the workspace right now, asked the way every module's tests ask:
 * as that member, outside the admin's browser session, which is left as it was.
 *
 * @return array<string, mixed>
 */
function capabilitiesOf(Workspace $workspace, ?User $member = null): array
{
    Auth::forgetGuards();
    $origin = adminTest()->withoutHeader('Origin');
    $capabilities = Tenants::as($origin, $member ?? $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->json();
    adminTest()->withoutHeader('X-Workspace-Id');
    Auth::forgetGuards();

    return $capabilities;
}

/**
 * The workspace's own activity log: `[action, user id]` of every entry, oldest first.
 *
 * @return list<array{0: string, 1: string|null}>
 */
function activityOf(Workspace $workspace): array
{
    return Tenants::within($workspace, fn () => ActivityLog::query()->orderBy('id')->get()->map(fn (ActivityLog $entry) => [$entry->action, $entry->user_id])->all());
}

/** The newest entry of the admin audit log for an action. */
function lastAudit(string $action): ?AdminAuditLog
{
    return AdminAuditLog::query()->where('action', $action)->orderByDesc('id')->first();
}

/**
 * Every route under /api/v1/admin as `[method, uri]`, with a made-up id in place of each parameter.
 *
 * @return list<array{0: string, 1: string}>
 */
function adminRoutes(): array
{
    $routes = [];
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/admin/')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = [$method, '/'.preg_replace('/\{[^}]+\}/', '01jabcdefghjkmnpqrstvwxyz0', $route->uri())];
        }
    }

    return $routes;
}
