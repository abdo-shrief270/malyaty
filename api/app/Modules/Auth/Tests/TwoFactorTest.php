<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/Helpers.php';

it('matches the RFC 6238 test vectors', function () {
    // The RFC's SHA-1 secret "12345678901234567890" in base32, six digits.
    $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    expect(Totp::at($secret, 59))->toBe('287082')
        ->and(Totp::at($secret, 1111111109))->toBe('081804')
        ->and(Totp::at($secret, 1234567890))->toBe('005924')
        ->and(Totp::at($secret, 2000000000))->toBe('279037');
});

it('accepts the code of the step before and after, and nothing further', function () {
    $secret = Totp::generateSecret();
    $now = 1_800_000_000;

    expect(Totp::verify($secret, Totp::at($secret, $now), $now))->not->toBeNull()
        ->and(Totp::verify($secret, Totp::at($secret, $now - 30), $now))->not->toBeNull()
        ->and(Totp::verify($secret, Totp::at($secret, $now + 30), $now))->not->toBeNull()
        ->and(Totp::verify($secret, Totp::at($secret, $now - 90), $now))->toBeNull()
        ->and(Totp::verify($secret, 'abcdef', $now))->toBeNull()
        ->and(Totp::verify($secret, '', $now))->toBeNull();
});

it('switches two-factor authentication on in two steps', function () {
    $user = signedInBrowser();

    $setup = fresh()->postJson('/api/v1/auth/2fa/enable')->assertOk()->assertContract();
    $secret = $setup->json('data.secret');
    expect($setup->json('data.otpauth_url'))->toStartWith('otpauth://totp/')->toContain($secret);
    // Not on until a code from the app proves the secret arrived.
    expect($user->refresh()->hasTwoFactorEnabled())->toBeFalse();

    fresh()->postJson('/api/v1/auth/2fa/confirm', ['code' => '000000'])->assertApiError(422, 'two_factor_invalid')->assertContract();
    fresh()->postJson('/api/v1/auth/2fa/confirm', [])->assertValidationFailed(['code'])->assertContract();

    $confirmed = fresh()->postJson('/api/v1/auth/2fa/confirm', ['code' => codeFor($secret)])->assertOk()->assertContract();
    expect($confirmed->json('data.recovery_codes'))->toHaveCount(8)
        ->and($user->refresh()->hasTwoFactorEnabled())->toBeTrue();
    fresh()->getJson('/api/v1/me')->assertJsonPath('data.two_factor_enabled', true);

    fresh()->postJson('/api/v1/auth/2fa/enable')->assertApiError(409, 'two_factor_already_enabled')->assertContract();
    fresh()->postJson('/api/v1/auth/2fa/confirm', ['code' => codeFor($secret)])->assertApiError(409, 'two_factor_already_enabled')->assertContract();
});

it('keeps the secret and the recovery codes encrypted', function () {
    $user = User::factory()->withTwoFactor()->create();

    $row = DB::table('users')->where('id', $user->id)->first();
    expect($row->two_factor_secret)->not->toContain((string) $user->two_factor_secret)
        ->and($row->two_factor_recovery_codes)->not->toContain($user->two_factor_recovery_codes[0]);
    expect($user->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'password']);
});

it('asks for the second factor before a web sign-in is finished', function () {
    $user = User::factory()->withTwoFactor()->create();

    $first = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertOk()->assertContract()
        ->assertJsonPath('data.two_factor_required', true)
        ->assertJsonPath('data.user', null);
    $challenge = $first->json('data.challenge');
    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');

    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => '000000'])
        ->assertApiError(422, 'two_factor_invalid')->assertContract();
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge])->assertValidationFailed(['code'])->assertContract();

    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertOk()->assertContract()
        ->assertJsonPath('data.two_factor_required', false)
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.device.platform', 'web');

    fresh()->getJson('/api/v1/me')->assertOk();
    // A challenge finishes one sign-in.
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertApiError(422, 'two_factor_challenge_expired')->assertContract();
});

it('finishes a mobile sign-in with a recovery code, which then is used up', function () {
    $user = User::factory()->withTwoFactor()->create();
    $recovery = $user->two_factor_recovery_codes[0];
    $credentials = ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android'];

    $challenge = fresh()->postJson('/api/v1/auth/token', $credentials)->assertOk()->assertJsonPath('data.token', null)->json('data.challenge');
    $done = fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'recovery_code' => $recovery])
        ->assertOk()->assertContract()->assertJsonPath('data.device.name', 'Pixel');
    asDevice($done->json('data.token'))->getJson('/api/v1/me')->assertOk();

    expect($user->refresh()->two_factor_recovery_codes)->toBe(['recovery-two']);

    $again = asSomebodyNew()->postJson('/api/v1/auth/token', $credentials)->json('data.challenge');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $again, 'recovery_code' => $recovery])
        ->assertApiError(422, 'two_factor_invalid');
});

it('does not take the same authenticator code twice', function () {
    $user = User::factory()->withTwoFactor()->create();
    $code = codeFor((string) $user->two_factor_secret);
    $credentials = ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android'];

    $first = fresh()->postJson('/api/v1/auth/token', $credentials)->json('data.challenge');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $first, 'code' => $code])->assertOk();

    $second = fresh()->postJson('/api/v1/auth/token', $credentials)->json('data.challenge');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $second, 'code' => $code])->assertApiError(422, 'two_factor_invalid');
});

it('ends a challenge after five wrong codes', function () {
    $user = User::factory()->withTwoFactor()->create();
    $challenge = fresh()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android',
    ])->json('data.challenge');

    foreach (range(1, 5) as $attempt) {
        fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertApiError(422, 'two_factor_invalid');
    }

    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertApiError(422, 'two_factor_challenge_expired');
});

it('lets a challenge run out', function () {
    $user = User::factory()->withTwoFactor()->create();
    $challenge = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.challenge');

    $this->travel(11)->minutes();

    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertApiError(422, 'two_factor_challenge_expired');
});

it('asks for the second factor again before a sensitive action', function () {
    Route::middleware(['api', 'auth:sanctum', 'two-factor.recent'])->post('/api/v1/_test/sensitive', fn () => response()->noContent());

    $user = User::factory()->withTwoFactor()->create();
    $challenge = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.challenge');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])->assertOk();

    // Fresh from a sign-in with a code: open.
    fresh()->postJson('/api/v1/_test/sensitive')->assertNoContent();

    $this->travel(16)->minutes();
    fresh()->postJson('/api/v1/_test/sensitive')->assertApiError(403, 'two_factor_required');

    fresh()->postJson('/api/v1/auth/2fa/challenge', ['code' => '000000'])->assertApiError(422, 'two_factor_invalid');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['code' => codeFor((string) $user->two_factor_secret)])
        ->assertOk()->assertContract()->assertJsonPath('data.user.id', $user->id);
    fresh()->postJson('/api/v1/_test/sensitive')->assertNoContent();
});

it('lets users without two-factor authentication through sensitive actions', function () {
    Route::middleware(['api', 'auth:sanctum', 'two-factor.recent'])->post('/api/v1/_test/sensitive', fn () => response()->noContent());
    signedInBrowser();

    fresh()->postJson('/api/v1/_test/sensitive')->assertNoContent();
});

it('needs a signed-in user to confirm without a challenge', function () {
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['code' => '123456'])->assertApiError(401, 'unauthenticated')->assertContract();
});

it('switches two-factor authentication off with a code', function () {
    $user = signedInBrowser(User::factory()->withTwoFactor()->create());
    // signedInBrowser stops at the challenge for this user; finish it.
    $challenge = fresh()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.challenge');
    fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'recovery_code' => $user->two_factor_recovery_codes[0]])->assertOk();

    fresh()->postJson('/api/v1/auth/2fa/disable', ['code' => '000000'])->assertApiError(422, 'two_factor_invalid')->assertContract();
    fresh()->postJson('/api/v1/auth/2fa/disable', [])->assertValidationFailed(['code', 'recovery_code'])->assertContract();
    fresh()->postJson('/api/v1/auth/2fa/disable', ['code' => codeFor((string) $user->two_factor_secret)])->assertNoContent()->assertContract();

    $user->refresh();
    expect($user->hasTwoFactorEnabled())->toBeFalse()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull();
});

it('opens sensitive actions right after a mobile sign-in with a code', function () {
    Route::middleware(['api', 'auth:sanctum', 'two-factor.recent'])->post('/api/v1/_test/sensitive', fn () => response()->noContent());
    $user = User::factory()->withTwoFactor()->create();
    $credentials = ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android'];

    $challenge = fresh()->postJson('/api/v1/auth/token', $credentials)->json('data.challenge');
    $token = fresh()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertOk()->json('data.token');

    asDevice($token)->postJson('/api/v1/_test/sensitive')->assertNoContent();

    $this->travel(16)->minutes();
    asDevice($token)->postJson('/api/v1/_test/sensitive')->assertApiError(403, 'two_factor_required');
});

it('finishes a browser sign-in only in a browser', function () {
    $user = User::factory()->withTwoFactor()->create();
    $challenge = asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.challenge');

    // A client without a session cannot be given one.
    asSomebodyNew()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])
        ->assertApiError(422, 'two_factor_challenge_expired')->assertContract();

    asBrowser()->postJson('/api/v1/auth/2fa/challenge', ['challenge' => $challenge, 'code' => codeFor((string) $user->two_factor_secret)])->assertOk();
});
