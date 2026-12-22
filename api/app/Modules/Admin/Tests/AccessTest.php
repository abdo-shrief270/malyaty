<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';

it('answers the session of a super-admin with who they are and what the panel shows', function () {
    $admin = asSuperAdmin();

    $response = panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract();

    expect($response->json('data'))->toEqual([
        'user' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email],
        'two_factor' => ['enabled' => false, 'required' => false, 'recent' => true],
        'sections' => ['users', 'workspaces', 'plans', 'modules', 'audit_log'],
        'impersonation' => ['minutes' => 30, 'reason_min_length' => 10, 'reason_max_length' => 500],
    ]);
});

it('has every admin route behind the gate, and every change behind a recent second factor', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/admin/'));

    expect($routes->count())->toBeGreaterThan(20);
    foreach ($routes as $route) {
        $middleware = $route->gatherMiddleware();
        $label = implode('|', $route->methods()).' '.$route->uri();

        expect($middleware)->toContain('auth:sanctum', 'admin')
            // Platform routes, not tenant routes.
            ->not->toContain('tenant', 'workspace');
        expect(in_array('two-factor.recent', $middleware, true))->toBe(! in_array('GET', $route->methods(), true), $label);
    }
});

it('refuses a guest on every admin route', function () {
    foreach (adminRoutes() as [$method, $uri]) {
        panel()->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();
    }
});

it('refuses a signed-in user who is not a super-admin on every admin route', function () {
    signInToWeb(User::factory()->create());

    foreach (adminRoutes() as [$method, $uri]) {
        panel()->json($method, $uri)->assertApiError(403, 'admin_forbidden')->assertContract();
    }
});

it('refuses a workspace owner: owning a workspace gives nothing on the platform', function () {
    $workspace = Tenants::workspace();
    signInToWeb($workspace->owner);

    panel()->getJson('/api/v1/admin/session')->assertApiError(403, 'admin_forbidden');
    panel()->withHeader('X-Workspace-Id', $workspace->id)->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertApiError(403, 'admin_forbidden');
    panel()->withHeader('X-Workspace-Id', $workspace->id)->putJson('/api/v1/admin/workspaces/'.$workspace->id.'/plan', ['plan_id' => 'x'])
        ->assertApiError(403, 'admin_forbidden');
});

it('refuses a super-admin on a device token, on every admin route', function () {
    $admin = superAdmin();
    $token = deviceTokenOf($admin);

    foreach (adminRoutes() as [$method, $uri]) {
        adminNewVisitor()->withToken($token)->json($method, $uri)->assertApiError(403, 'admin_forbidden')->assertContract();
    }
    // The token itself is fine: it is the admin's own app.
    adminNewVisitor()->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $admin->id);
});

it('refuses a token that is sent from the web app\'s origin as well', function () {
    $token = deviceTokenOf(superAdmin());

    adminNewVisitor()->withToken($token)->withHeader('Origin', 'http://localhost:3000')->getJson('/api/v1/admin/session')
        ->assertApiError(403, 'admin_forbidden');
});

it('refuses a super-admin without two-factor authentication where it is required, and says what to do', function () {
    config(['admin.require_two_factor' => true]);
    asSuperAdmin();

    foreach (adminRoutes() as [$method, $uri]) {
        panel()->json($method, $uri)->assertApiError(403, 'admin_two_factor_setup_required')->assertContract();
    }

    asSuperAdmin(User::factory()->withTwoFactor()->create());
    panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract()
        ->assertJsonPath('data.two_factor', ['enabled' => true, 'required' => true, 'recent' => true]);
});

it('requires two-factor authentication in production unless it is switched off', function () {
    $in = function (string $environment, ?string $switch = null): bool {
        $before = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null];
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $environment;
        if ($switch !== null) {
            $_SERVER['ADMIN_REQUIRE_TWO_FACTOR'] = $switch;
        }
        try {
            return (require config_path('admin.php'))['require_two_factor'];
        } finally {
            [$_SERVER['APP_ENV'], $_ENV['APP_ENV']] = $before;
            unset($_SERVER['ADMIN_REQUIRE_TWO_FACTOR']);
        }
    };

    expect($in('production'))->toBeTrue()
        ->and($in('production', 'false'))->toBeFalse()
        ->and($in('local'))->toBeFalse()
        ->and($in('local', 'true'))->toBeTrue()
        ->and(config('admin.require_two_factor'))->toBeFalse();
});

it('refuses a suspended super-admin', function () {
    $admin = asSuperAdmin();
    panel()->getJson('/api/v1/admin/session')->assertOk();

    $admin->delete();

    expect(SuperAdmins::is($admin))->toBeTrue()->and(SuperAdmins::isActive($admin))->toBeFalse();
    // A suspended user is nobody to the API: the session no longer finds them.
    panel()->getJson('/api/v1/admin/session')->assertApiError(401, 'unauthenticated');
    panel()->getJson('/api/v1/admin/users')->assertApiError(401, 'unauthenticated');
});

it('refuses somebody whose super-admin was revoked, from the next request on', function () {
    $admin = asSuperAdmin();
    panel()->getJson('/api/v1/admin/users')->assertOk();

    $this->artisan('admin:revoke', ['email' => $admin->email])->assertSuccessful();

    panel()->getJson('/api/v1/admin/users')->assertApiError(403, 'admin_forbidden');
});

it('asks for a recent second factor before a change, and for nothing before a read', function () {
    $admin = asSuperAdmin(User::factory()->withTwoFactor()->create());
    $user = User::factory()->create();

    // Signing in proved the second factor a moment ago.
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk();

    $this->travel(16)->minutes();

    panel()->getJson('/api/v1/admin/session')->assertOk()->assertJsonPath('data.two_factor.recent', false);
    panel()->getJson('/api/v1/admin/users')->assertOk();
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertApiError(403, 'two_factor_required')->assertContract();
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Chargeback fraud'])->assertApiError(403, 'two_factor_required');
    expect($user->refresh()->trashed())->toBeFalse();

    panel()->postJson('/api/v1/auth/2fa/challenge', ['recovery_code' => 'recovery-one'])->assertOk();

    panel()->getJson('/api/v1/admin/session')->assertJsonPath('data.two_factor.recent', true);
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk();
    expect($admin->refresh()->two_factor_recovery_codes)->toBe(['recovery-two']);
});

it('tells somebody who is not a super-admin exactly that, whatever their second factor', function () {
    signInToWeb(User::factory()->withTwoFactor()->create());
    $this->travel(16)->minutes();

    panel()->postJson('/api/v1/admin/plans', ['key' => 'pro', 'name' => 'Pro'])->assertApiError(403, 'admin_forbidden');
});

it('makes nobody a super-admin by default, and offers no way to become one through the API', function () {
    $registered = panel()->postJson('/api/v1/auth/register', [
        'name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'a-long-password', 'super_admin_at' => now()->toIso8601String(),
    ])->assertCreated();
    panel()->patchJson('/api/v1/me', ['name' => 'Mona A.', 'super_admin_at' => now()->toIso8601String(), 'super_admin' => true])->assertOk();

    $user = User::query()->findOrFail($registered->json('data.user.id'));

    expect(SuperAdmins::is($user))->toBeFalse()
        ->and((new User)->isFillable(SuperAdmins::COLUMN))->toBeFalse()
        ->and(User::query()->whereNotNull(SuperAdmins::COLUMN)->count())->toBe(0);
    expect($registered->json('data.user'))->not->toHaveKey('super_admin_at')->not->toHaveKey('super_admin');
    panel()->getJson('/api/v1/admin/session')->assertApiError(403, 'admin_forbidden');
});

it('grants and revokes by email from the console, and writes both to the audit log', function () {
    $user = User::factory()->create(['email' => 'support@example.com']);

    $this->artisan('admin:grant', ['email' => 'nobody@example.com'])->assertFailed();
    $this->artisan('admin:grant', ['email' => 'Support@Example.com'])->assertSuccessful();

    expect(SuperAdmins::is($user->refresh()))->toBeTrue();
    $granted = lastAudit('super_admin.granted');
    expect($granted->admin_id)->toBeNull()
        ->and($granted->subject_type)->toBe('user')
        ->and($granted->subject_id)->toBe($user->id)
        ->and($granted->subject_label)->toBe('support@example.com')
        ->and($granted->ip)->toBeNull();

    // Granting twice changes nothing and writes nothing.
    $this->artisan('admin:grant', ['email' => 'support@example.com'])->assertSuccessful();
    expect(AdminAuditLog::query()->where('action', 'super_admin.granted')->count())->toBe(1);

    $this->artisan('admin:revoke', ['email' => 'support@example.com'])->assertSuccessful();
    expect(SuperAdmins::is($user->refresh()))->toBeFalse()
        ->and(lastAudit('super_admin.revoked')->subject_id)->toBe($user->id);

    $this->artisan('admin:revoke', ['email' => 'support@example.com'])->assertSuccessful();
    $this->artisan('admin:revoke', ['email' => 'nobody@example.com'])->assertFailed();
    expect(AdminAuditLog::query()->count())->toBe(2);
});
