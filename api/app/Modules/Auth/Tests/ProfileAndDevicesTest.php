<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;

require_once __DIR__.'/Helpers.php';

it('shows the signed-in user and nothing secret', function () {
    $user = signedInBrowser(User::factory()->create(['phone' => '+201000000000']));

    $response = fresh()->getJson('/api/v1/me')->assertOk()->assertContract();

    expect($response->json('data'))->toMatchArray([
        'id' => $user->id, 'email' => $user->email, 'phone' => '+201000000000', 'email_verified' => true, 'two_factor_enabled' => false,
    ])->not->toHaveKeys(['password', 'two_factor_secret', 'remember_token']);
});

it('needs a sign-in for every profile route', function (string $method, string $uri) {
    fresh()->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();
})->with([
    ['GET', '/api/v1/me'],
    ['PATCH', '/api/v1/me'],
    ['GET', '/api/v1/me/devices'],
    ['DELETE', '/api/v1/me/devices/01jabcdefghjkmnpqrstvwxyz0'],
    ['POST', '/api/v1/auth/2fa/enable'],
    ['POST', '/api/v1/auth/2fa/confirm'],
    ['POST', '/api/v1/auth/2fa/disable'],
]);

it('updates the profile', function () {
    $user = signedInBrowser();

    fresh()->patchJson('/api/v1/me', [
        'name' => 'New Name', 'phone' => null, 'locale' => 'ar', 'display_currency' => 'USD', 'timezone' => 'Asia/Riyadh',
        // Not a field of the profile: ignored.
        'email' => 'other@example.com', 'email_verified_at' => null,
    ])->assertOk()->assertContract()
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.locale', 'ar')
        ->assertJsonPath('data.display_currency', 'USD')
        ->assertJsonPath('data.timezone', 'Asia/Riyadh')
        ->assertJsonPath('data.email', $user->email);

    fresh()->patchJson('/api/v1/me', ['locale' => 'fr', 'timezone' => 'Nowhere', 'display_currency' => 'usd', 'name' => ''])
        ->assertValidationFailed(['locale', 'timezone', 'display_currency', 'name'])->assertContract();
});

it('lists the devices that are signed in and marks this one', function () {
    $user = User::factory()->create();
    fresh()->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android']);
    $token = fresh()->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'iPhone', 'platform' => 'ios'])->json('data.token');
    UserDevice::query()->where('name', 'Pixel')->update(['last_seen_at' => now()->subDay()]);
    $user->devices()->create(['platform' => 'web', 'name' => 'Old browser', 'last_seen_at' => now()->subWeek(), 'revoked_at' => now()]);

    $response = asDevice($token)->getJson('/api/v1/me/devices')->assertOk()->assertContract();

    expect($response->json('data.*.name'))->toBe(['iPhone', 'Pixel'])
        ->and($response->json('data.*.current'))->toBe([true, false])
        ->and($response->json('data.0'))->not->toHaveKeys(['push_token', 'token_id']);
});

it('signs another device out from the devices screen', function () {
    $user = User::factory()->create();
    $phone = fresh()->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android']);
    asSomebodyNew();
    signedInBrowser($user);

    fresh()->deleteJson('/api/v1/me/devices/'.$phone->json('data.device.id'))->assertNoContent()->assertContract();

    fresh()->getJson('/api/v1/me/devices')->assertJsonCount(1, 'data');
    fresh()->deleteJson('/api/v1/me/devices/'.$phone->json('data.device.id'))->assertApiError(404, 'not_found')->assertContract();
    asDevice($phone->json('data.token'))->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('refuses a browser session whose device was signed out elsewhere', function () {
    $user = signedInBrowser();
    fresh()->getJson('/api/v1/me')->assertOk();

    UserDevice::query()->where('user_id', $user->id)->update(['revoked_at' => now()]);

    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('cannot see or sign out the devices of another user', function () {
    $other = User::factory()->create();
    $theirs = $other->devices()->create(['platform' => 'web', 'name' => 'Theirs', 'last_seen_at' => now()]);
    signedInBrowser();

    fresh()->getJson('/api/v1/me/devices')->assertJsonCount(1, 'data')->assertJsonMissing(['name' => 'Theirs']);
    fresh()->deleteJson('/api/v1/me/devices/'.$theirs->id)->assertApiError(404, 'not_found');
    expect($theirs->refresh()->revoked_at)->toBeNull();
});

it('remembers when a device was last seen, without writing on every request', function () {
    $user = signedInBrowser();
    $device = UserDevice::query()->where('user_id', $user->id)->sole();
    $first = $device->last_seen_at;

    $this->travel(2)->minutes();
    fresh()->getJson('/api/v1/me')->assertOk();
    expect($device->refresh()->last_seen_at->equalTo($first))->toBeTrue();

    $this->travel(10)->minutes();
    fresh()->getJson('/api/v1/me')->assertOk();
    expect($device->refresh()->last_seen_at->greaterThan($first))->toBeTrue();
});

it('gives a session that started elsewhere a device row', function () {
    $user = User::factory()->create();

    asBrowser()->actingAs($user, 'web')->getJson('/api/v1/me')->assertOk();

    expect(UserDevice::query()->where('user_id', $user->id)->sole()->platform)->toBe('web');
});
