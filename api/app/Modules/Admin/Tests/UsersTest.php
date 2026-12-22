<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Helpers.php';

/** The ids of a list answer, in the order they came. */
function idsOf(TestResponse $response): array
{
    return array_column($response->json('data'), 'id');
}

it('lists every user, newest first, without anything secret', function () {
    $admin = asSuperAdmin();
    $older = User::factory()->create(['name' => 'Omar', 'created_at' => now()->subDays(2)]);
    $newer = User::factory()->withTwoFactor()->create(['name' => 'Nada', 'created_at' => now()->addMinute(), 'phone' => '+201001234567']);

    $response = panel()->getJson('/api/v1/admin/users')->assertOk()->assertContract();

    expect(idsOf($response))->toBe([$newer->id, $admin->id, $older->id]);
    expect($response->json('data.0'))->toMatchArray([
        'id' => $newer->id, 'name' => 'Nada', 'email' => $newer->email, 'phone' => '+201001234567',
        'email_verified' => true, 'two_factor_enabled' => true, 'super_admin' => false, 'suspended' => false, 'suspended_at' => null,
        'can' => ['suspend' => true, 'restore' => false, 'impersonate' => true],
    ]);
    expect($response->json('data.1'))->toMatchArray([
        'id' => $admin->id, 'super_admin' => true, 'can' => ['suspend' => false, 'restore' => false, 'impersonate' => false],
    ]);
    expect($response->json('meta'))->toBe(['next_cursor' => null]);

    $body = $response->getContent();
    foreach (['password', 'remember_token', 'two_factor_secret', 'recovery', $newer->two_factor_secret, $newer->password] as $secret) {
        expect($body)->not->toContain((string) $secret);
    }
});

it('pages through the users with a cursor', function () {
    asSuperAdmin();
    User::factory()->count(6)->sequence(fn ($sequence) => ['created_at' => now()->subMinutes($sequence->index + 1)])->create();

    $first = panel()->getJson('/api/v1/admin/users?limit=3')->assertOk()->assertContract();
    expect($first->json('data'))->toHaveCount(3)->and($first->json('meta.next_cursor'))->toBeString();

    $second = panel()->getJson('/api/v1/admin/users?limit=3&cursor='.$first->json('meta.next_cursor'))->assertOk()->assertContract();
    $third = panel()->getJson('/api/v1/admin/users?limit=3&cursor='.$second->json('meta.next_cursor'))->assertOk();

    $seen = [...idsOf($first), ...idsOf($second), ...idsOf($third)];
    expect($seen)->toHaveCount(7)->and(array_unique($seen))->toHaveCount(7)
        ->and($third->json('meta'))->toBe(['next_cursor' => null]);

    panel()->getJson('/api/v1/admin/users?cursor=not-a-cursor')->assertValidationFailed(['cursor'])->assertContract();
    panel()->getJson('/api/v1/admin/users?limit=1000')->assertValidationFailed(['limit']);

    // Written by hand: the right columns, with a date the database cannot read.
    $position = json_decode(base64_decode(strtr($first->json('meta.next_cursor'), '-_', '+/')), true);
    $forged = (new Cursor([...array_diff_key($position, ['_pointsToNextItems' => 0]), array_key_first($position) => 'yesterday-ish']))->encode();
    panel()->getJson('/api/v1/admin/users?cursor='.$forged)->assertValidationFailed(['cursor'])->assertContract();
});

it('searches the users by name and by email', function () {
    asSuperAdmin();
    $mona = User::factory()->create(['name' => 'Mona Farouk', 'email' => 'mona@clinic.example']);
    $karim = User::factory()->create(['name' => 'Karim', 'email' => 'karim@farouk.example']);
    $percent = User::factory()->create(['name' => '100% Legal', 'email' => 'legal@example.com']);
    User::factory()->create(['name' => 'Somebody else', 'email' => 'else@example.com']);

    expect(idsOf(panel()->getJson('/api/v1/admin/users?search=FAROUK&sort=name')))->toBe([$karim->id, $mona->id])
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?search=mona@clinic')))->toBe([$mona->id])
        // What is typed is looked for as it is: % and _ match themselves.
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?search='.urlencode('0%'))))->toBe([$percent->id])
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?search='.urlencode('m_na'))))->toBe([])
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?search=nobody-like-this')))->toBe([]);
});

it('filters the users by suspended, verified, super-admin and two-factor', function () {
    $admin = asSuperAdmin();
    $plain = User::factory()->create();
    $unverified = User::factory()->unverified()->create();
    $twoFactor = User::factory()->withTwoFactor()->create();
    $suspended = User::factory()->create();
    $suspended->delete();

    $ids = fn (string $query): array => collect(idsOf(panel()->getJson('/api/v1/admin/users?'.$query)->assertOk()->assertContract()))->sort()->values()->all();
    $sorted = fn (User ...$users): array => collect($users)->pluck('id')->sort()->values()->all();

    expect($ids('filter[suspended]=true'))->toBe($sorted($suspended))
        ->and($ids('filter[suspended]=false'))->toBe($sorted($admin, $plain, $unverified, $twoFactor))
        ->and($ids('filter[verified]=false'))->toBe($sorted($unverified))
        ->and($ids('filter[verified]=1&filter[suspended]=0'))->toBe($sorted($admin, $plain, $twoFactor))
        ->and($ids('filter[super_admin]=true'))->toBe($sorted($admin))
        ->and($ids('filter[super_admin]=false&filter[two_factor]=true'))->toBe($sorted($twoFactor))
        ->and($ids('filter[two_factor]=false&filter[suspended]=true'))->toBe($sorted($suspended));

    $suspendedRow = panel()->getJson('/api/v1/admin/users?filter[suspended]=true')->json('data.0');
    expect($suspendedRow['suspended'])->toBeTrue()
        ->and($suspendedRow['suspended_at'])->not->toBeNull()
        ->and($suspendedRow['can'])->toBe(['suspend' => false, 'restore' => true, 'impersonate' => false]);
});

it('refuses a list query it does not understand', function () {
    asSuperAdmin();

    panel()->getJson('/api/v1/admin/users?filter[suspended]=maybe')->assertValidationFailed(['filter.suspended'])->assertContract();
    panel()->getJson('/api/v1/admin/users?sort=password')->assertValidationFailed(['sort']);
    panel()->getJson('/api/v1/admin/users?search='.str_repeat('a', 101))->assertValidationFailed(['search']);
    panel()->getJson('/api/v1/admin/users?filter=suspended')->assertValidationFailed(['filter']);
});

it('sorts the users', function () {
    $admin = asSuperAdmin(User::factory()->create(['name' => 'Bassem', 'email' => 'b@example.com']));
    $a = User::factory()->create(['name' => 'Aya', 'email' => 'z@example.com']);
    $c = User::factory()->create(['name' => 'Camelia', 'email' => 'a@example.com']);

    expect(idsOf(panel()->getJson('/api/v1/admin/users?sort=name')))->toBe([$a->id, $admin->id, $c->id])
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?sort=-name')))->toBe([$c->id, $admin->id, $a->id])
        ->and(idsOf(panel()->getJson('/api/v1/admin/users?sort=email')))->toBe([$c->id, $admin->id, $a->id]);
});

it('shows one user with their workspaces, roles and signed-in devices', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Nile Studio', 'type' => 'business']);
    $user = $workspace->owner;
    $other = Tenants::workspace(null, ['name' => 'Family']);
    Tenants::member($other, 'viewer', $user);
    $closed = Tenants::workspace(null, ['name' => 'Old shop']);
    Tenants::member($closed, 'admin', $user);
    $closed->delete();
    $token = deviceTokenOf($user);
    $revoked = UserDevice::query()->create(['user_id' => $user->id, 'platform' => 'ios', 'name' => 'Old iPhone', 'last_seen_at' => now()->subMonth(), 'revoked_at' => now()]);
    signInToWeb($user);
    panel()->getJson('/api/v1/me')->assertOk();

    asSuperAdmin();
    $response = panel()->getJson('/api/v1/admin/users/'.$user->id)->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray(['id' => $user->id, 'email' => $user->email, 'email_verified' => true, 'two_factor_enabled' => false]);
    $workspaces = collect($response->json('data.workspaces'))->keyBy('name');
    expect($workspaces)->toHaveCount(3);
    expect($workspaces['Nile Studio'])->toMatchArray(['id' => $workspace->id, 'type' => 'business', 'is_owner' => true, 'status' => 'active', 'closed' => false])
        ->and($workspaces['Nile Studio']['role']['key'])->toBe('owner')
        ->and($workspaces['Family'])->toMatchArray(['id' => $other->id, 'is_owner' => false, 'closed' => false])
        ->and($workspaces['Family']['role']['key'])->toBe('viewer')
        ->and($workspaces['Old shop'])->toMatchArray(['closed' => true])
        ->and($workspaces['Old shop']['role']['key'])->toBe('admin');

    $devices = collect($response->json('data.devices'));
    expect($devices->pluck('platform')->sort()->values()->all())->toBe(['android', 'web'])
        ->and($devices->pluck('id'))->not->toContain($revoked->id)
        ->and($devices->firstWhere('platform', 'android')['name'])->toBe('Pixel');

    expect($response->getContent())->not->toContain($token)->not->toContain('token')->not->toContain('password');
});

it('answers 404 for a user who does not exist', function () {
    asSuperAdmin();

    panel()->getJson('/api/v1/admin/users/01jabcdefghjkmnpqrstvwxyz0')->assertApiError(404, 'not_found')->assertContract();
    panel()->postJson('/api/v1/admin/users/01jabcdefghjkmnpqrstvwxyz0/suspend', ['reason' => 'Chargeback fraud'])->assertApiError(404, 'not_found');
    panel()->postJson('/api/v1/admin/users/01jabcdefghjkmnpqrstvwxyz0/sign-out')->assertApiError(404, 'not_found');
});

it('suspends a user: signed out everywhere, cannot sign in, and it is on record why', function () {
    $user = User::factory()->create();
    $token = deviceTokenOf($user);
    $admin = asSuperAdmin();

    $response = panel()->withHeader('User-Agent', 'PanelBrowser/1.0')
        ->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => '  Chargeback fraud, ticket 4411  '])
        ->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray(['id' => $user->id, 'suspended' => true, 'devices' => []])
        ->and($response->json('data.suspended_at'))->not->toBeNull()
        ->and($response->json('data.can'))->toBe(['suspend' => false, 'restore' => true, 'impersonate' => false]);
    expect(User::query()->find($user->id))->toBeNull()
        ->and(User::withTrashed()->find($user->id)->trashed())->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0);

    $audit = lastAudit('user.suspended');
    expect($audit->admin_id)->toBe($admin->id)
        ->and($audit->subject_type)->toBe('user')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->subject_label)->toBe($user->email)
        ->and($audit->changes)->toEqual(['reason' => 'Chargeback fraud, ticket 4411', 'devices' => 1])
        ->and($audit->ip)->toBe('127.0.0.1')
        ->and($audit->user_agent)->toBe('PanelBrowser/1.0');
    // One entry for the suspension; the sign-out inside it is part of it.
    expect(AdminAuditLog::query()->where('action', 'user.signed_out_everywhere')->count())->toBe(0);

    // Still in the panel, where they are restored.
    panel()->getJson('/api/v1/admin/users/'.$user->id)->assertOk()->assertContract()->assertJsonPath('data.suspended', true);
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Once more'])->assertApiError(409, 'user_already_suspended')->assertContract();

    adminNewVisitor()->withToken($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    adminNewVisitor();
    panel()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(422);
});

it('needs a reason to suspend', function () {
    asSuperAdmin();
    $user = User::factory()->create();

    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend")->assertValidationFailed(['reason'])->assertContract();
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'x'])->assertValidationFailed(['reason']);
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => str_repeat('a', 501)])->assertValidationFailed(['reason']);
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => ['a list']])->assertValidationFailed(['reason']);

    expect($user->refresh()->trashed())->toBeFalse()->and(AdminAuditLog::query()->where('action', 'user.suspended')->count())->toBe(0);
});

it('never suspends a super-admin, the admin themself included', function () {
    $admin = asSuperAdmin();
    $colleague = superAdmin();

    panel()->postJson("/api/v1/admin/users/{$colleague->id}/suspend", ['reason' => 'Left the company'])
        ->assertApiError(422, 'cannot_suspend_super_admin')->assertContract();
    panel()->postJson("/api/v1/admin/users/{$admin->id}/suspend", ['reason' => 'By mistake'])->assertApiError(422, 'cannot_suspend_super_admin');

    expect($colleague->refresh()->trashed())->toBeFalse()->and($admin->refresh()->trashed())->toBeFalse();
});

it('restores a suspended user, who signs in again with the same password', function () {
    $user = User::factory()->create();
    $admin = asSuperAdmin();
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Chargeback fraud'])->assertOk();

    $response = panel()->postJson("/api/v1/admin/users/{$user->id}/restore")->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray(['id' => $user->id, 'suspended' => false, 'suspended_at' => null])
        ->and(User::query()->find($user->id))->not->toBeNull();
    $audit = lastAudit('user.restored');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_id)->toBe($user->id);

    panel()->postJson("/api/v1/admin/users/{$user->id}/restore")->assertApiError(409, 'user_not_suspended')->assertContract();

    signInToWeb($user);
    panel()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
});

it('signs a user out everywhere', function () {
    $user = User::factory()->create(['remember_token' => 'old-remember-token']);
    $token = deviceTokenOf($user);
    deviceTokenOf($user);
    $bystander = User::factory()->create();
    $bystanderToken = deviceTokenOf($bystander);
    $admin = asSuperAdmin();

    $response = panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk()->assertContract();

    expect($response->json('meta.devices'))->toBe(2)
        ->and($response->json('data.devices'))->toBe([])
        ->and($user->devices()->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and($user->refresh()->remember_token)->not->toBe('old-remember-token')
        ->and($bystander->devices()->whereNull('revoked_at')->count())->toBe(1);
    $audit = lastAudit('user.signed_out_everywhere');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_id)->toBe($user->id)->and($audit->changes)->toBe(['devices' => 2]);

    // Again is fine: there is nobody left to sign out.
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk()->assertJsonPath('meta.devices', 0);

    adminNewVisitor()->withToken($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    adminNewVisitor()->withToken($bystanderToken)->getJson('/api/v1/me')->assertOk();
});

it('signs a browser session of the user out on its next request', function () {
    $user = User::factory()->create();
    signInToWeb($user);
    panel()->getJson('/api/v1/me')->assertOk();
    $session = app('session')->all();

    asSuperAdmin();
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk()->assertJsonPath('meta.devices', 1);

    // The user's browser comes back with its cookie.
    adminNewVisitor();
    app('session')->replace($session);
    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('signs one device of a user out and leaves the others', function () {
    $user = User::factory()->create();
    $phone = deviceTokenOf($user);
    $tablet = deviceTokenOf($user);
    [$first, $second] = $user->devices()->orderBy('id')->get()->all();
    $stranger = User::factory()->create();
    deviceTokenOf($stranger);
    $strangerDevice = $stranger->devices()->firstOrFail();
    $admin = asSuperAdmin();

    panel()->deleteJson("/api/v1/admin/users/{$user->id}/devices/{$first->id}")->assertNoContent()->assertContract();

    expect($first->refresh()->revoked_at)->not->toBeNull()
        ->and($second->refresh()->revoked_at)->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(1);
    $audit = lastAudit('user.device_revoked');
    expect($audit->admin_id)->toBe($admin->id)->and($audit->subject_id)->toBe($user->id)
        ->and($audit->changes)->toEqual(['device' => 'Pixel', 'platform' => 'android']);

    // Signed out already, somebody else's, or not there at all.
    panel()->deleteJson("/api/v1/admin/users/{$user->id}/devices/{$first->id}")->assertApiError(404, 'not_found')->assertContract();
    panel()->deleteJson("/api/v1/admin/users/{$user->id}/devices/{$strangerDevice->id}")->assertApiError(404, 'not_found');
    panel()->deleteJson("/api/v1/admin/users/{$user->id}/devices/01jabcdefghjkmnpqrstvwxyz0")->assertApiError(404, 'not_found');
    expect($strangerDevice->refresh()->revoked_at)->toBeNull()->and(AdminAuditLog::query()->where('action', 'user.device_revoked')->count())->toBe(1);

    adminNewVisitor()->withToken($phone)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    adminNewVisitor()->withToken($tablet)->getJson('/api/v1/me')->assertOk();
});

it('closes every signed-in route to a suspended user at once, in the browser and on their phone', function () {
    $workspace = Tenants::workspace();
    $user = $workspace->owner;
    $token = deviceTokenOf($user);
    signInToWeb($user);
    panel()->getJson('/api/v1/me')->assertOk();
    $session = app('session')->all();
    asSuperAdmin();
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Chargeback fraud'])->assertOk();

    $tried = 0;
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $signedIn = array_filter(app('router')->gatherRouteMiddleware($route), fn ($middleware) => is_string($middleware) && str_starts_with($middleware, Authenticate::class));
        if (! str_starts_with($route->uri(), 'api/v1/') || $signedIn === []) {
            continue;
        }
        $method = $route->methods()[0];
        $uri = '/'.preg_replace('/\{[^}]+\}/', '01jabcdefghjkmnpqrstvwxyz0', $route->uri());

        adminNewVisitor()->withToken($token)->withHeader('X-Workspace-Id', $workspace->id)->json($method, $uri)->assertApiError(401, 'unauthenticated');
        adminNewVisitor();
        app('session')->replace($session);
        panel()->withHeader('X-Workspace-Id', $workspace->id)->json($method, $uri)->assertApiError(401, 'unauthenticated');
        $tried++;
    }
    expect($tried)->toBeGreaterThan(40);
});

it('ends a sign-in that was waiting for its second factor when the user was suspended', function () {
    $user = User::factory()->withTwoFactor()->create();
    adminNewVisitor();
    $challenge = panel()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('data.challenge');
    asSuperAdmin();
    panel()->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Chargeback fraud'])->assertOk();

    adminNewVisitor();
    panel()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'recovery_code' => 'recovery-one'])->assertApiError(422, 'two_factor_challenge_expired');
    panel()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});
