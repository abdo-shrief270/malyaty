<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use Laravel\Sanctum\PersonalAccessToken;

require_once __DIR__.'/Helpers.php';

it('signs in on the web with a cookie session', function () {
    $user = User::factory()->create(['email' => 'mona@example.com']);

    asBrowser()->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36')
        ->postJson('/api/v1/auth/login', ['email' => ' MONA@example.com', 'password' => 'password'])
        ->assertOk()->assertContract()
        ->assertJsonPath('data.two_factor_required', false)
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.token', null)
        ->assertJsonPath('data.device.platform', 'web')
        ->assertJsonPath('data.device.name', 'Chrome · macOS');

    fresh()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('does not start a web session for a client without cookies', function () {
    $user = User::factory()->create();

    fresh()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertApiError(400, 'session_unavailable')->assertContract();
});

it('signs in on a mobile device with a token', function () {
    $user = User::factory()->create();

    $response = fresh()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'iPhone 16', 'platform' => 'ios', 'push_token' => 'apns',
    ])->assertOk()->assertContract()->assertJsonPath('data.device.platform', 'ios');

    $device = UserDevice::query()->sole();
    expect($device->push_token)->toBe('apns')->and($device->token_id)->not->toBeNull();

    asDevice($response->json('data.token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
});

it('answers the same for a wrong password and an unknown email', function () {
    $user = User::factory()->create();

    $wrong = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])
        ->assertApiError(422, 'invalid_credentials')->assertContract();
    $unknown = fresh()->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'nope'])
        ->assertApiError(422, 'invalid_credentials');

    expect($wrong->json())->toBe($unknown->json());
    fresh()->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'nope', 'device_name' => 'Pixel', 'platform' => 'android'])
        ->assertApiError(422, 'invalid_credentials')->assertContract();
    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('validates the sign-in fields', function () {
    asBrowser()->postJson('/api/v1/auth/login', [])->assertValidationFailed(['email', 'password'])->assertContract();
    fresh()->postJson('/api/v1/auth/token', ['email' => 'a@example.com', 'password' => 'x', 'platform' => 'web'])
        ->assertValidationFailed(['device_name', 'platform'])->assertContract();
});

it('slows down guessing a password', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(422);
    }

    $blocked = fresh()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertApiError(429, 'rate_limited')->assertContract();
    expect($blocked->json('error.details.retry_after'))->toBeInt()->toBeGreaterThan(0);

    // Somebody else on the same address still gets in.
    $other = User::factory()->create();
    fresh()->postJson('/api/v1/auth/login', ['email' => $other->email, 'password' => 'password'])->assertOk();
});

it('signs out of a web session', function () {
    signedInBrowser();

    fresh()->postJson('/api/v1/auth/logout')->assertNoContent()->assertContract();

    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated')->assertContract();
    expect(UserDevice::query()->sole()->revoked_at)->not->toBeNull();
    fresh()->postJson('/api/v1/auth/logout')->assertApiError(401, 'unauthenticated')->assertContract();
});

it('signs out of a mobile device and the token stops working', function () {
    $user = User::factory()->create();
    $token = fresh()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android',
    ])->json('data.token');

    asDevice($token)->postJson('/api/v1/auth/logout')->assertNoContent();

    asDevice($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(UserDevice::query()->sole()->revoked_at)->not->toBeNull();
});

it('refuses a token that is not one', function () {
    asDevice('1|not-a-real-token')->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});
