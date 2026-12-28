<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Auth\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;

require_once __DIR__.'/Helpers.php';

it('emails a reset link that opens the web app in the user\'s language', function (string $locale, string $prefix) {
    Notification::fake();
    config(['product.web_url' => 'https://app.example.test']);
    $user = User::factory()->create(['email' => 'mona@example.com', 'locale' => $locale]);

    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => 'Mona@example.com'])->assertNoContent()->assertContract();

    Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $mail) use ($prefix): bool {
        return str_starts_with($mail->url, $prefix.'/auth/reset-password?token=')
            && str_contains($mail->url, 'email=mona%40example.com');
    });
})->with([
    ['ar', 'https://app.example.test'],
    ['en', 'https://app.example.test/en'],
]);

it('does not say whether an address has an account', function () {
    Notification::fake();

    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.com'])->assertNoContent();
    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => 'nope'])->assertValidationFailed(['email'])->assertContract();

    Notification::assertNothingSent();
});

it('sets a new password from the link and signs every device out', function () {
    $user = User::factory()->create();
    $token = fresh()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android',
    ])->json('data.token');
    $reset = Password::broker()->createToken($user);

    asSomebodyNew()->postJson('/api/v1/auth/password/reset', ['email' => $user->email, 'token' => $reset, 'password' => 'a new password'])
        ->assertNoContent()->assertContract();

    expect(Hash::check('a new password', $user->refresh()->password))->toBeTrue()
        ->and(PersonalAccessToken::query()->count())->toBe(0)
        ->and(UserDevice::query()->whereNull('revoked_at')->count())->toBe(0);
    asDevice($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');

    // The link works once.
    asSomebodyNew()->postJson('/api/v1/auth/password/reset', ['email' => $user->email, 'token' => $reset, 'password' => 'another one'])
        ->assertApiError(422, 'reset_link_invalid')->assertContract();
});

it('refuses a wrong reset link or a weak password', function () {
    $user = User::factory()->create();
    $reset = Password::broker()->createToken($user);

    fresh()->postJson('/api/v1/auth/password/reset', ['email' => $user->email, 'token' => 'wrong', 'password' => 'a new password'])
        ->assertApiError(422, 'reset_link_invalid');
    fresh()->postJson('/api/v1/auth/password/reset', ['email' => 'nobody@example.com', 'token' => $reset, 'password' => 'a new password'])
        ->assertApiError(422, 'reset_link_invalid');
    fresh()->postJson('/api/v1/auth/password/reset', ['email' => $user->email, 'token' => $reset, 'password' => 'short'])
        ->assertValidationFailed(['password'])->assertContract();

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});

it('changes the password from the profile and keeps only this session', function () {
    $user = User::factory()->create();
    $token = fresh()->postJson('/api/v1/auth/token', [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android',
    ])->json('data.token');
    asSomebodyNew();
    signedInBrowser($user);

    fresh()->patchJson('/api/v1/me', ['password' => 'a new password'])->assertValidationFailed(['current_password'])->assertContract();
    fresh()->patchJson('/api/v1/me', ['password' => 'a new password', 'current_password' => 'wrong'])->assertValidationFailed(['current_password']);
    fresh()->patchJson('/api/v1/me', ['password' => 'a new password', 'current_password' => 'password'])->assertOk()->assertContract();

    expect(Hash::check('a new password', $user->refresh()->password))->toBeTrue();
    // This browser stays signed in, the phone is out.
    fresh()->getJson('/api/v1/me')->assertOk();
    fresh()->getJson('/api/v1/me/devices')->assertJsonCount(1, 'data')->assertJsonPath('data.0.platform', 'web');
    asDevice($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
});

it('never leaves the reset link readable in the queue', function () {
    config(['queue.default' => 'database', 'product.web_url' => 'https://app.example.test']);
    $user = User::factory()->create(['email' => 'mona@example.com']);

    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])->assertNoContent();

    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->toContain('SendQueuedNotifications')
        ->not->toContain('reset-password')
        ->not->toContain('token=')
        ->not->toContain('mona');
});

it('limits each public route on its own', function () {
    Notification::fake();
    foreach (range(1, 10) as $attempt) {
        fresh()->postJson('/api/v1/auth/password/forgot', ['email' => "nobody{$attempt}@example.com"])->assertNoContent();
    }

    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.com'])->assertApiError(429, 'rate_limited');
    // Asking for reset links does not lock the same address out of registering.
    fresh()->postJson('/api/v1/auth/register', [])->assertValidationFailed(['email']);
});

it('does not flood an inbox with reset links, from however many addresses they are asked for', function () {
    Notification::fake();

    foreach (range(1, 5) as $visitor) {
        fresh()->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$visitor}"])->postJson('/api/v1/auth/password/forgot', ['email' => 'mona@example.com'])->assertNoContent();
    }

    fresh()->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])->postJson('/api/v1/auth/password/forgot', ['email' => 'MONA@example.com'])->assertStatus(429)->assertContract();
    fresh()->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])->postJson('/api/v1/auth/password/forgot', ['email' => 'omar@example.com'])->assertNoContent();
});
