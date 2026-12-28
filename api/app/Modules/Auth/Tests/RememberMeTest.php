<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Auth\Support\Totp;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/Helpers.php';

function rememberCookieName(): string
{
    return Auth::guard('web')->getRecallerName();
}

/** Signs in with "remember me" in a browser of its own and answers with the cookie that browser keeps. */
function rememberedBrowser(User $user): string
{
    asSomebodyNew();
    $cookie = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])
        ->assertOk()->getCookie(rememberCookieName());
    expect($cookie)->not->toBeNull();

    return (string) $cookie->getValue();
}

/** A browser whose session is over and that has nothing left but the cookie. */
function returningWith(string $cookie): TestCase
{
    asSomebodyNew();

    return sending($cookie);
}

/** One more request of the same browser, which still sends the cookie. */
function sending(string $cookie): TestCase
{
    return asBrowser()->withCredentials()->withCookie(rememberCookieName(), $cookie);
}

function assertForgotten(TestResponse $response): void
{
    $cookie = $response->getCookie(rememberCookieName(), false);
    expect($cookie?->isCleared())->toBeTrue();
}

it('lets a remembered browser back in after its session is over, as the device it was', function () {
    $user = User::factory()->create();
    $cookie = rememberedBrowser($user);

    returningWith($cookie)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);

    expect($user->devices()->count())->toBe(1);
    sending($cookie)->getJson('/api/v1/me/devices')->assertJsonCount(1, 'data')->assertJsonPath('data.0.current', true);
});

it('does not let a browser back in once its device is signed out, and leaves the others alone', function () {
    $user = User::factory()->create();
    $lost = rememberedBrowser($user);
    $lostDevice = $user->devices()->sole();
    $kept = rememberedBrowser($user);

    asBrowser()->deleteJson('/api/v1/me/devices/'.$lostDevice->id)->assertNoContent();

    returningWith($lost)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    expect($user->devices()->count())->toBe(2);
    returningWith($kept)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
});

it('forgets a browser that is signed out while its session is open, and leaves the others alone', function () {
    $user = User::factory()->create();
    $kept = rememberedBrowser($user);
    $keptDevice = $user->devices()->sole();
    $lost = rememberedBrowser($user);

    UserDevice::query()->whereKeyNot($keptDevice->id)->update(['revoked_at' => now()]);

    assertForgotten(sending($lost)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated'));
    sending($lost)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    returningWith($kept)->getJson('/api/v1/me')->assertOk();
});

it('signs the browser out for good when it came back with the cookie before', function () {
    $user = User::factory()->create();
    $cookie = rememberedBrowser($user);
    returningWith($cookie)->getJson('/api/v1/me')->assertOk();
    $device = $user->devices()->sole();

    // From another browser, without the cookie.
    returningWith('');
    signedInBrowser($user);
    fresh()->deleteJson('/api/v1/me/devices/'.$device->id)->assertNoContent();

    returningWith($cookie)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('forgets only the browser that signs out', function () {
    $user = User::factory()->create();
    $kept = rememberedBrowser($user);
    $leaving = rememberedBrowser($user);

    assertForgotten(sending($leaving)->postJson('/api/v1/auth/logout')->assertNoContent());

    returningWith($leaving)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    returningWith($kept)->getJson('/api/v1/me')->assertOk();
});

it('replaces the cookie and the device when a remembered browser signs in again', function () {
    $user = User::factory()->create();
    $old = rememberedBrowser($user);

    $login = sending($old)->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    // Not remembered this time, so nothing of the first sign-in is left to come back with.
    assertForgotten($login);
    expect($user->devices()->whereNull('revoked_at')->pluck('id')->all())->toBe([$login->json('data.device.id')]);
    returningWith($old)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('remembers a browser after the second factor too', function () {
    $secret = Totp::generateSecret();
    $user = User::factory()->withTwoFactor($secret)->create();
    $challenge = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])->json('data.challenge');
    $cookie = fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor($secret)])->assertOk()->getCookie(rememberCookieName());

    returningWith((string) $cookie?->getValue())->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    expect($user->devices()->count())->toBe(1);
});

it('refuses a cookie that names no device, or the device of somebody else', function () {
    $user = User::factory()->create();
    [$id, $token, $hash] = explode('|', rememberedBrowser($user));
    [$userToken] = explode('.', $token);
    $theirs = User::factory()->create()->devices()->create(['platform' => 'web', 'name' => 'Theirs', 'last_seen_at' => now()]);

    returningWith("{$id}|{$token}|{$hash}")->getJson('/api/v1/me')->assertOk();
    returningWith("{$id}|{$userToken}|{$hash}")->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    returningWith("{$id}|{$userToken}.{$theirs->id}|{$hash}")->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});
