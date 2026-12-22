<?php

use App\Modules\Admin\Actions\CloseImpersonation;
use App\Modules\Admin\Actions\RevokeSuperAdmin;
use App\Modules\Admin\Actions\SignOutUserEverywhere;
use App\Modules\Admin\Actions\StartImpersonation;
use App\Modules\Admin\Http\Middleware\GuardImpersonation;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Auth\Http\Middleware\RequireRecentTwoFactor;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\InviteToken;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

require_once __DIR__.'/Helpers.php';

const SUPPORT_REASON = 'Ticket 4411: the budget page is empty';

/** The signed-in admin starts acting as the user. */
function actAs(User $user, string $reason = SUPPORT_REASON): TestResponse
{
    return panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => $reason])->assertCreated();
}

/** The answer says that the session is impersonated, and until when. */
function assertAnnounced(TestResponse $response, string $label = ''): TestResponse
{
    $expires = Impersonation::query()->orderByDesc('id')->firstOrFail()->expires_at->toIso8601ZuluString();
    expect($response->headers->get('X-Impersonation'))->toBe('active', $label)
        ->and($response->headers->get('X-Impersonation-Expires-At'))->toBe($expires, $label);

    return $response;
}

function assertNotAnnounced(TestResponse $response): TestResponse
{
    return $response->assertHeaderMissing('X-Impersonation')->assertHeaderMissing('X-Impersonation-Expires-At');
}

/** A request of the web app inside the workspace. */
function panelIn(Workspace $workspace): TestCase
{
    return panel()->withHeader('X-Workspace-Id', $workspace->id);
}

it('turns the session into the user\'s, says so on every answer, and gives it back', function () {
    $this->freezeSecond();
    $workspace = Tenants::workspace(null, ['name' => 'Nile Studio']);
    $user = $workspace->owner;
    $admin = asSuperAdmin();
    assertNotAnnounced(panel()->getJson('/api/v1/me')->assertOk());
    assertNotAnnounced(panel()->getJson('/api/v1/impersonation')->assertApiError(404, 'not_impersonating')->assertContract());

    $before = app('session')->getId();
    $token = app('session')->token();
    $started = assertAnnounced(actAs($user)->assertContract());
    $during = app('session')->getId();

    expect($started->json('data'))->toBe([
        'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
        'admin' => ['id' => $admin->id, 'name' => $admin->name],
        'started_at' => now()->toIso8601ZuluString(),
        'expires_at' => now()->addMinutes(30)->toIso8601ZuluString(),
        'redirect_to' => '/app',
    ]);
    // A new session id and a new CSRF token: the old ones open nothing.
    expect($during)->not->toBe($before)->and(app('session')->token())->not->toBe($token);

    assertAnnounced(panel()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id));
    assertAnnounced(panel()->getJson('/api/v1/me/workspaces')->assertOk())->assertJsonPath('data.0.id', $workspace->id);
    assertAnnounced(panelIn($workspace)->getJson('/api/v1/me/capabilities')->assertOk());
    $this->withoutHeader('X-Workspace-Id');

    $state = assertAnnounced(panel()->getJson('/api/v1/impersonation')->assertOk()->assertContract());
    expect($state->json('data'))->toBe(array_diff_key($started->json('data'), ['redirect_to' => true]));

    $stopped = panel()->deleteJson('/api/v1/impersonation')->assertNoContent()->assertContract()->assertHeader('X-Impersonation-Ended', 'admin');
    assertNotAnnounced($stopped);
    expect(app('session')->getId())->not->toBe($during)
        ->and(app('session')->has(ImpersonationSession::KEY))->toBeFalse();

    // The admin again, on the device they had, with the panel open.
    assertNotAnnounced(panel()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $admin->id));
    panel()->getJson('/api/v1/admin/session')->assertOk();
    panel()->deleteJson('/api/v1/impersonation')->assertApiError(404, 'not_impersonating')->assertContract();
    expect($admin->devices()->count())->toBe(1);
});

it('says that the session is impersonated on errors too', function () {
    $workspace = Tenants::workspace();
    asSuperAdmin();
    actAs($workspace->owner);

    // Refused by the workspace check, by validation, by a missing row, by a throttle and by the impersonation itself.
    assertAnnounced(panel()->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden'));
    assertAnnounced(panelIn($workspace)->patchJson('/api/v1/workspaces/'.$workspace->id, ['locale' => 'fr'])->assertValidationFailed(['locale']));
    assertAnnounced(panelIn($workspace)->getJson('/api/v1/members/01jabcdefghjkmnpqrstvwxyz0')->assertApiError(404, 'not_found'));
    assertAnnounced(panel()->patchJson('/api/v1/me', ['name' => 'Somebody'])->assertApiError(403, 'impersonation_forbidden'));

    Route::middleware(['api', 'auth:sanctum'])->get('api/v1/impersonation-probe/broken', fn () => throw new RuntimeException('broken'));
    Route::middleware(['api', 'auth:sanctum', 'throttle:1,1'])->get('api/v1/impersonation-probe/limited', fn () => 'ok');
    assertAnnounced(panel()->getJson('/api/v1/impersonation-probe/broken')->assertStatus(500));
    panel()->getJson('/api/v1/impersonation-probe/limited')->assertOk();
    assertAnnounced(panel()->getJson('/api/v1/impersonation-probe/limited')->assertStatus(429));
});

it('lets the web app read the headers across origins', function () {
    asSuperAdmin();

    $exposed = strtolower((string) actAs(User::factory()->create())->headers->get('Access-Control-Expose-Headers'));

    expect(array_map(trim(...), explode(',', $exposed)))
        ->toContain('x-impersonation', 'x-impersonation-expires-at', 'x-impersonation-ended');
});

it('runs the guard between the opening of the session and authentication', function () {
    $priority = array_flip(app(HttpKernel::class)->getMiddlewarePriority());

    expect($priority[GuardImpersonation::class])
        ->toBeGreaterThan($priority[EnsureFrontendRequestsAreStateful::class])
        ->toBeLessThan($priority[AuthenticatesRequests::class]);
});

it('writes the start and the stop to the audit log: who, whom, when, from where and why', function () {
    $user = User::factory()->create();
    $admin = asSuperAdmin();

    $this->withHeader('User-Agent', 'PanelBrowser/1.0');
    actAs($user, '  '.SUPPORT_REASON.'  ');
    $this->travel(12)->minutes();
    panel()->deleteJson('/api/v1/impersonation')->assertNoContent();

    $row = Impersonation::query()->sole();
    expect($row->admin_id)->toBe($admin->id)->and($row->user_id)->toBe($user->id)
        ->and($row->reason)->toBe(SUPPORT_REASON)
        ->and($row->ip)->toBe('127.0.0.1')->and($row->user_agent)->toBe('PanelBrowser/1.0')
        ->and($row->ended_reason)->toBe('stopped')->and($row->ended_at)->not->toBeNull();

    foreach (['impersonation.started', 'impersonation.stopped'] as $action) {
        $audit = lastAudit($action);
        expect($audit->admin_id)->toBe($admin->id)
            ->and($audit->subject_type)->toBe('user')->and($audit->subject_id)->toBe($user->id)->and($audit->subject_label)->toBe($user->email)
            ->and($audit->ip)->toBe('127.0.0.1')->and($audit->user_agent)->toBe('PanelBrowser/1.0');
    }
    expect(lastAudit('impersonation.started')->changes)->toEqual([
        'impersonation' => $row->id, 'reason' => SUPPORT_REASON, 'expires_at' => $row->expires_at->toIso8601ZuluString(),
    ])->and(lastAudit('impersonation.stopped')->changes)->toEqual([
        'impersonation' => $row->id, 'ended' => 'stopped', 'started_at' => $row->started_at->toIso8601ZuluString(), 'minutes' => 12,
    ]);
});

it('refuses to start on a super-admin, on a suspended user, without a reason, or for somebody who is not there', function () {
    $admin = asSuperAdmin();
    $colleague = superAdmin();
    $suspended = User::factory()->create();
    $suspended->delete();
    $user = User::factory()->create();
    $start = fn (array $data): TestResponse => panel()->postJson('/api/v1/admin/impersonations', $data);

    $start(['user_id' => $colleague->id, 'reason' => SUPPORT_REASON])->assertApiError(422, 'cannot_impersonate_super_admin')->assertContract();
    $start(['user_id' => $admin->id, 'reason' => SUPPORT_REASON])->assertApiError(422, 'cannot_impersonate_super_admin');
    $start(['user_id' => $suspended->id, 'reason' => SUPPORT_REASON])->assertApiError(422, 'cannot_impersonate_suspended')->assertContract();
    $start([])->assertValidationFailed(['user_id', 'reason'])->assertContract();
    $start(['user_id' => $user->id])->assertValidationFailed(['reason']);
    $start(['user_id' => $user->id, 'reason' => '   support   '])->assertValidationFailed(['reason']);
    $start(['user_id' => $user->id, 'reason' => str_repeat('a', 501)])->assertValidationFailed(['reason']);
    $start(['user_id' => '01jabcdefghjkmnpqrstvwxyz0', 'reason' => SUPPORT_REASON])->assertValidationFailed(['user_id']);
    $start(['user_id' => [$user->id], 'reason' => SUPPORT_REASON])->assertValidationFailed(['user_id']);

    assertNotAnnounced(panel()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $admin->id));
    expect(Impersonation::query()->count())->toBe(0)->and(lastAudit('impersonation.started'))->toBeNull();
});

it('refuses a start outside a super-admin\'s browser session, also when the action is called directly', function () {
    $user = User::factory()->create();
    $stranger = User::factory()->create();

    expect(fn () => app(StartImpersonation::class)->handle(request(), $stranger, $user, SUPPORT_REASON))
        ->toThrow(ApiException::class)
        ->and(Impersonation::query()->count())->toBe(0);
});

it('needs a recent second factor to start, and never carries one across', function () {
    $user = User::factory()->withTwoFactor()->create();
    $admin = asSuperAdmin(User::factory()->withTwoFactor()->create());
    $this->travel(16)->minutes();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => SUPPORT_REASON])->assertApiError(403, 'two_factor_required')->assertContract();

    panel()->postJson('/api/v1/auth/2fa/challenge', ['recovery_code' => 'recovery-one'])->assertOk();
    expect(app('session')->has('auth.two_factor_confirmed_at'))->toBeTrue();
    actAs($user);

    // The user has two-factor too: what the admin proved must not count as theirs.
    expect(app('session')->has('auth.two_factor_confirmed_at'))->toBeFalse();
    panel()->postJson('/api/v1/auth/2fa/challenge', ['recovery_code' => 'recovery-one'])->assertApiError(403, 'impersonation_forbidden');
    expect($user->refresh()->two_factor_recovery_codes)->toBe(['recovery-one', 'recovery-two']);

    // Even if something put one in the user's session, it does not come back with the admin.
    app('session')->put('auth.two_factor_confirmed_at', now()->getTimestamp());
    app('session')->save();
    panel()->deleteJson('/api/v1/impersonation')->assertNoContent();

    panel()->getJson('/api/v1/admin/session')->assertOk()->assertJsonPath('data.user.id', $admin->id)->assertJsonPath('data.two_factor.recent', false);
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertApiError(403, 'two_factor_required');
});

it('ends at the time limit: the next request says so and signs the browser out', function (string $method, string $uri) {
    $user = User::factory()->create();
    asSuperAdmin();
    actAs($user);

    $this->travel(29)->minutes();
    assertAnnounced(panel()->getJson('/api/v1/me')->assertOk());
    $this->travel(2)->minutes();

    assertNotAnnounced(panel()->json($method, $uri)->assertApiError(401, 'impersonation_expired'));

    // Nobody is signed in: neither the user nor the admin.
    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    panel()->getJson('/api/v1/admin/session')->assertApiError(401, 'unauthenticated');
    expect(Impersonation::query()->sole()->ended_reason)->toBe('expired')
        ->and(lastAudit('impersonation.stopped')->changes['ended'])->toBe('expired')
        ->and(AdminAuditLog::query()->where('action', 'impersonation.stopped')->count())->toBe(1);
})->with([
    'a read' => ['GET', '/api/v1/me'],
    'the state' => ['GET', '/api/v1/impersonation'],
    'the stop' => ['DELETE', '/api/v1/impersonation'],
    'a refused change' => ['PATCH', '/api/v1/me'],
    'the panel' => ['GET', '/api/v1/admin/session'],
    'a route for guests' => ['GET', '/api/v1/invites/unknown-token'],
    'a sign-out' => ['POST', '/api/v1/auth/logout'],
]);

it('takes the time limit from the configuration', function () {
    config(['admin.impersonation.minutes' => 5]);
    asSuperAdmin();
    panel()->getJson('/api/v1/admin/session')->assertJsonPath('data.impersonation.minutes', 5);
    actAs(User::factory()->create());

    $this->travel(6)->minutes();
    panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired');
});

it('lets the browser sign in again after it ended', function () {
    $admin = asSuperAdmin();
    actAs(User::factory()->create());
    $this->travel(31)->minutes();
    panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired');

    panel()->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
    panel()->getJson('/api/v1/admin/session')->assertOk();
});

it('refuses the user\'s own account, sign-in and devices while impersonating', function () {
    $workspace = Tenants::workspace();
    $user = $workspace->owner;
    $phone = deviceTokenOf($user);
    $phoneDevice = $user->devices()->firstOrFail();
    $inviting = Tenants::workspace();
    $inviteToken = InviteToken::generate();
    $invitation = Tenants::within($inviting, fn () => WorkspaceMember::query()->create([
        'invited_email' => $user->email, 'role_id' => Role::system('member')->id, 'status' => WorkspaceMember::INVITED,
        'invite_token' => InviteToken::hash($inviteToken), 'invite_expires_at' => now()->addWeek(), 'invited_by' => $inviting->owner_id,
    ]));
    asSuperAdmin();
    actAs($user);
    $before = $user->refresh()->getAttributes();

    foreach ([
        ['PATCH', 'me', ['name' => 'Renamed']],
        ['PATCH', 'me', ['email' => 'new@example.com', 'current_password' => 'password']],
        ['PATCH', 'me', ['password' => 'a-new-password', 'current_password' => 'password']],
        ['POST', 'auth/2fa/enable', []],
        ['POST', 'auth/2fa/confirm', ['code' => '123456']],
        ['POST', 'auth/2fa/disable', ['code' => '123456']],
        ['POST', 'auth/2fa/challenge', ['code' => '123456']],
        ['POST', 'auth/email/resend', []],
        ['POST', 'auth/email/verify', ['token' => 'x']],
        ['POST', 'auth/password/forgot', ['email' => $user->email]],
        ['POST', 'auth/password/reset', ['email' => $user->email, 'token' => 'x', 'password' => 'a-new-password']],
        ['POST', 'auth/login', ['email' => $user->email, 'password' => 'password']],
        ['POST', 'auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android']],
        ['POST', 'auth/register', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'a-new-password']],
        ['DELETE', 'me/devices/'.$phoneDevice->id, []],
        ['POST', 'invites/'.$inviteToken.'/accept', []],
    ] as [$method, $path, $data]) {
        assertAnnounced(panel()->json($method, '/api/v1/'.$path, $data)->assertApiError(403, 'impersonation_forbidden'), $method.' '.$path);
    }

    expect($user->refresh()->getAttributes())->toEqual($before)
        ->and($phoneDevice->refresh()->revoked_at)->toBeNull()
        ->and(Tenants::within($inviting, fn () => $invitation->refresh()->status))->toBe('invited')
        ->and(User::query()->where('email', 'x@example.com')->exists())->toBeFalse();
    adminNewVisitor()->withToken($phone)->getJson('/api/v1/me')->assertOk();
});

it('refuses deleting a workspace and handing it over, and lets the rest of the workspace work', function () {
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace, 'member');
    $memberId = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->firstOrFail()->id);
    asSuperAdmin();
    actAs($workspace->owner);

    panelIn($workspace)->deleteJson('/api/v1/workspaces/'.$workspace->id)->assertApiError(403, 'impersonation_forbidden');
    panelIn($workspace)->patchJson('/api/v1/members/'.$memberId, ['role_id' => Role::system('owner')->id])->assertApiError(403, 'impersonation_forbidden');
    expect($workspace->refresh()->trashed())->toBeFalse()->and($workspace->owner_id)->not->toBe($member->id);

    assertAnnounced(panelIn($workspace)->patchJson('/api/v1/workspaces/'.$workspace->id, ['name' => 'Fixed name'])->assertOk());
    assertAnnounced(panelIn($workspace)->patchJson('/api/v1/members/'.$memberId, ['role_id' => Role::system('viewer')->id])->assertOk());
    assertAnnounced(panelIn($workspace)->putJson('/api/v1/me/ui-prefs', ['hidden_modules' => []])->assertOk());
    $this->withoutHeader('X-Workspace-Id');
    assertAnnounced(panel()->postJson('/api/v1/workspaces', ['type' => 'personal', 'name' => 'Second', 'base_currency' => 'EGP', 'country' => 'EG', 'timezone' => 'Africa/Cairo', 'locale' => 'ar'])->assertCreated());
});

it('refuses every admin route while impersonating, reads too', function () {
    asSuperAdmin();
    actAs(User::factory()->create());

    foreach (adminRoutes() as [$method, $uri]) {
        assertAnnounced(panel()->json($method, $uri)->assertApiError(403, 'impersonation_forbidden')->assertContract(), $method.' '.$uri);
    }
    expect(Impersonation::query()->count())->toBe(1);
});

it('refuses by itself what a later module adds: account changes and everything behind the second factor', function () {
    Route::middleware('api')->prefix('api/v1')->group(function (): void {
        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('me/later', fn () => ['data' => 'read']);
            Route::post('me/data-export', fn () => ['data' => 'done']);
            Route::delete('me', fn () => ['data' => 'done']);
            Route::put('me/later', fn () => ['data' => 'done']);
        });
        Route::middleware('tenant')->group(function (): void {
            Route::post('later-things', fn () => ['data' => 'done']);
            Route::post('api-tokens', fn () => ['data' => 'done']);
            Route::post('later-exports', fn () => ['data' => 'done'])->middleware('two-factor.recent');
            Route::get('later-exports', fn () => ['data' => 'read'])->middleware(RequireRecentTwoFactor::class);
        });
    });
    $workspace = Tenants::workspace();
    asSuperAdmin();
    actAs($workspace->owner);

    panel()->getJson('/api/v1/me/later')->assertOk();
    foreach ([['POST', 'me/data-export'], ['DELETE', 'me'], ['PUT', 'me/later']] as [$method, $path]) {
        panel()->json($method, '/api/v1/'.$path)->assertApiError(403, 'impersonation_forbidden');
    }

    panelIn($workspace)->postJson('/api/v1/later-things')->assertOk();
    foreach ([['POST', 'api-tokens'], ['POST', 'later-exports'], ['GET', 'later-exports']] as [$method, $path]) {
        panelIn($workspace)->json($method, '/api/v1/'.$path)->assertApiError(403, 'impersonation_forbidden');
    }

    // The same routes are open to the user themself, whose account has no second factor to ask for.
    $this->withoutHeader('X-Workspace-Id');
    signInToWeb($workspace->owner);
    panel()->postJson('/api/v1/me/data-export')->assertOk();
    panelIn($workspace)->postJson('/api/v1/later-exports')->assertOk();
});

it('has every route that changes something outside a workspace refused, or named as allowed', function () {
    $open = [];
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();
        if (! str_starts_with($route->uri(), 'api/v1/') || in_array('GET', $route->methods(), true) || array_intersect(['tenant', 'workspace', ResolveWorkspace::class], $middleware) !== []) {
            continue;
        }
        // The guard is on the route at all.
        expect(app('router')->gatherRouteMiddleware($route))->toContain(GuardImpersonation::class);
        $open[] = implode('|', $route->methods()).' '.substr($route->uri(), 7);
    }
    $allowed = array_map(fn (array $entry): string => $entry[0].' '.$entry[1], config('admin.impersonation.allowed'));

    expect($allowed)->toBe(['DELETE impersonation', 'POST workspaces'])
        ->and(array_values(array_intersect($open, $allowed)))->toEqualCanonicalizing($allowed);
});

it('shows the session to the user as support, never as a device of their own, and only while it lasts', function () {
    $user = User::factory()->create(['locale' => 'ar']);
    $token = deviceTokenOf($user);
    $admin = asSuperAdmin();
    actAs($user);
    // The user agent of the admin's browser is not what the user reads.
    panel()->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0')->getJson('/api/v1/me')->assertOk();
    $adminSession = app('session')->all();

    $devices = adminNewVisitor()->withToken($token)->getJson('/api/v1/me/devices')->assertOk()->json('data');
    $name = __('admin::impersonation.device_name', ['app' => config('app.name')], 'ar');
    expect(array_column($devices, 'name'))->toEqualCanonicalizing(['Pixel', $name])
        ->and($name)->toContain(config('app.name'));
    // Not among the admin's devices either, beyond the browser they signed in with.
    expect($admin->devices()->count())->toBe(1);

    adminNewVisitor();
    app('session')->replace($adminSession);
    panel()->deleteJson('/api/v1/impersonation')->assertNoContent()->assertHeader('X-Impersonation-Ended', 'admin');

    expect(array_column(adminNewVisitor()->withToken($token)->getJson('/api/v1/me/devices')->json('data'), 'name'))->toBe(['Pixel']);
});

it('ends when the user signs the support session out', function () {
    $user = User::factory()->create(['remember_token' => 'their-remember-token']);
    $token = deviceTokenOf($user);
    asSuperAdmin();
    actAs($user);
    $session = app('session')->all();
    $support = Impersonation::query()->sole()->device_id;

    adminNewVisitor()->withToken($token)->deleteJson('/api/v1/me/devices/'.$support)->assertNoContent();

    adminNewVisitor();
    app('session')->replace($session);
    assertNotAnnounced(panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired'));
    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');

    expect(Impersonation::query()->sole()->ended_reason)->toBe('session_ended')
        ->and(lastAudit('impersonation.stopped')->changes['ended'])->toBe('session_ended')
        // The user's own browsers stay remembered.
        ->and($user->refresh()->getRememberToken())->toBe('their-remember-token');
});

it('ends when the user is suspended or the admin loses the panel, and says so', function (Closure $happens) {
    $user = User::factory()->create();
    $admin = asSuperAdmin();
    actAs($user);

    $happens($user, $admin);

    panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired');
    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    expect(Impersonation::query()->sole()->ended_reason)->toBe('session_ended')
        ->and(lastAudit('impersonation.stopped')->admin_id)->toBe($admin->id);
})->with([
    'the user is suspended' => [fn (User $user, User $admin) => $user->delete()],
    'the super-admin is revoked' => [fn (User $user, User $admin) => app(RevokeSuperAdmin::class)->handle($admin)],
    'the admin is suspended' => [fn (User $user, User $admin) => $admin->delete()],
    'the admin is signed out everywhere' => [fn (User $user, User $admin) => app(SignOutUserEverywhere::class)->handle(null, $admin)],
    'the row is closed' => [fn (User $user, User $admin) => app(CloseImpersonation::class)->handle(Impersonation::query()->sole(), Impersonation::SESSION_ENDED)],
]);

it('signs out instead when a stop cannot give the session back, and the client can tell', function () {
    $admin = asSuperAdmin();
    actAs(User::factory()->create());
    $this->artisan('admin:revoke', ['email' => $admin->email])->assertSuccessful();

    assertNotAnnounced(panel()->deleteJson('/api/v1/impersonation')->assertNoContent()->assertHeader('X-Impersonation-Ended', 'signed_out')->assertContract());

    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    expect(Impersonation::query()->sole()->ended_reason)->toBe('session_ended');
});

it('ends with a sign-out, which leaves the user\'s own sign-ins alone', function () {
    $user = User::factory()->create(['remember_token' => 'their-remember-token']);
    $token = deviceTokenOf($user);
    asSuperAdmin();
    actAs($user);

    panel()->postJson('/api/v1/auth/logout')->assertNoContent();

    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    expect(Impersonation::query()->sole()->ended_reason)->toBe('session_ended')
        ->and($user->refresh()->getRememberToken())->toBe('their-remember-token');
    adminNewVisitor()->withToken($token)->getJson('/api/v1/me')->assertOk();
});

it('does not trust a marker that points at nothing or at somebody else', function () {
    $user = User::factory()->create();
    asSuperAdmin();
    actAs($user);
    $row = Impersonation::query()->sole()->id;

    foreach (['01jabcdefghjkmnpqrstvwxyz0', $row] as $id) {
        // Another user's session with a marker in it.
        signInToWeb(User::factory()->create());
        app('session')->put(ImpersonationSession::KEY, ['id' => $id]);
        app('session')->save();
        panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired');
        panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    }
});

it('leaves tokens and other sessions of the user alone', function () {
    $user = User::factory()->create();
    $token = deviceTokenOf($user);
    asSuperAdmin();
    actAs($user);

    assertNotAnnounced(adminNewVisitor()->withToken($token)->patchJson('/api/v1/me', ['name' => 'My own change'])->assertOk());
    signInToWeb($user);
    assertNotAnnounced(panel()->patchJson('/api/v1/me', ['name' => 'Again'])->assertOk());
    panel()->getJson('/api/v1/impersonation')->assertApiError(404, 'not_impersonating');
    adminNewVisitor()->withToken($token)->getJson('/api/v1/impersonation')->assertApiError(404, 'not_impersonating');
});

it('refuses a guest on the impersonation routes', function () {
    panel()->getJson('/api/v1/impersonation')->assertApiError(401, 'unauthenticated')->assertContract();
    panel()->deleteJson('/api/v1/impersonation')->assertApiError(401, 'unauthenticated')->assertContract();
});

it('closes from the scheduler what ran out without another request', function () {
    $user = User::factory()->create();
    asSuperAdmin();
    actAs($user);
    $this->artisan('admin:close-expired-impersonations')->assertSuccessful();
    expect(Impersonation::query()->sole()->ended_at)->toBeNull();

    $this->travel(31)->minutes();
    $this->artisan('admin:close-expired-impersonations')->assertSuccessful();
    $this->artisan('admin:close-expired-impersonations')->assertSuccessful();

    $row = Impersonation::query()->sole();
    expect($row->ended_reason)->toBe('expired')
        ->and(UserDevice::query()->findOrFail($row->device_id)->revoked_at)->not->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'impersonation.stopped')->count())->toBe(1)
        // Nobody's browser asked for it, so no address is claimed.
        ->and(lastAudit('impersonation.stopped')->ip)->toBeNull();

    // The browser finds out on its next request, and the stop is not written twice.
    panel()->getJson('/api/v1/me')->assertApiError(401, 'impersonation_expired');
    expect(AdminAuditLog::query()->where('action', 'impersonation.stopped')->count())->toBe(1);
});
