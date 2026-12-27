<?php

use App\Modules\Auth\Actions\SendEmailVerification;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\VerifyEmailNotification;
use App\Modules\Auth\Support\EmailVerificationToken;
use App\Modules\Kernel\Support\WebLink;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/Helpers.php';

it('registers from the web app, signs in and sends the verification link', function () {
    Notification::fake();

    $response = asBrowser()->postJson('/api/v1/auth/register', [
        'name' => 'Mona Adel',
        'email' => 'Mona@Example.com ',
        'password' => 'correct horse',
        'locale' => 'ar',
    ])->assertCreated()->assertContract();

    $response->assertJsonPath('data.two_factor_required', false)
        ->assertJsonPath('data.token', null)
        ->assertJsonPath('data.user.email', 'mona@example.com')
        ->assertJsonPath('data.user.locale', 'ar')
        ->assertJsonPath('data.user.display_currency', 'EGP')
        ->assertJsonPath('data.user.timezone', 'Africa/Cairo')
        ->assertJsonPath('data.user.email_verified', false)
        ->assertJsonPath('data.device.platform', 'web')
        ->assertJsonPath('data.device.current', true);

    $user = User::query()->where('email', 'mona@example.com')->firstOrFail();
    expect($user->password)->not->toBe('correct horse');
    Notification::assertSentTo($user, VerifyEmailNotification::class);

    fresh()->getJson('/api/v1/me')->assertOk()->assertContract()->assertJsonPath('data.id', $user->id);
});

it('registers from a mobile app with a device token', function () {
    Notification::fake();

    $response = fresh()->postJson('/api/v1/auth/register', [
        'name' => 'Omar',
        'email' => 'omar@example.com',
        'password' => 'correct horse',
        'device_name' => 'Pixel 9',
        'platform' => 'android',
        'push_token' => 'fcm-token',
        'referral_code' => 'FRIEND1',
    ])->assertCreated()->assertContract();

    $token = $response->json('data.token');
    expect($token)->toBeString()->not->toBeEmpty();
    $response->assertJsonPath('data.device.platform', 'android')->assertJsonPath('data.device.name', 'Pixel 9');
    expect(User::query()->where('email', 'omar@example.com')->value('referred_by_code'))->toBe('FRIEND1');

    asDevice($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', 'omar@example.com');
    fresh()->getJson('/api/v1/me/devices')->assertOk()->assertContract()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.current', true);
});

it('keeps which terms the user agreed to, and when', function () {
    Notification::fake();
    $this->travelTo('2027-01-10 12:00:00');
    $body = ['name' => 'Mona', 'password' => 'correct horse'];

    fresh()->postJson('/api/v1/auth/register', [...$body, 'email' => 'mona@example.com', 'terms_version' => '2026-12-28'])->assertCreated()->assertContract();
    // An app of before the terms, and one that says when they were accepted: that is ours to say.
    fresh()->postJson('/api/v1/auth/register', [...$body, 'email' => 'omar@example.com', 'terms_accepted_at' => '2020-01-01'])->assertCreated();

    $mona = User::query()->where('email', 'mona@example.com')->firstOrFail();
    $omar = User::query()->where('email', 'omar@example.com')->firstOrFail();
    expect($mona->terms_version)->toBe('2026-12-28')->and($mona->terms_accepted_at->toDateTimeString())->toBe('2027-01-10 12:00:00')
        ->and($omar->terms_version)->toBeNull()->and($omar->terms_accepted_at)->toBeNull();
});

it('takes the language of the request when none is given', function () {
    Notification::fake();

    $this->withHeader('Accept-Language', 'ar')->postJson('/api/v1/auth/register', [
        'name' => 'Sara', 'email' => 'sara@example.com', 'password' => 'correct horse',
    ])->assertCreated()->assertJsonPath('data.user.locale', 'ar');
});

it('refuses a bad registration', function (array $change, string $field) {
    User::factory()->create(['email' => 'taken@example.com']);

    fresh()->postJson('/api/v1/auth/register', [...[
        'name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'correct horse',
    ], ...$change])->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'bad email' => [['email' => 'not-an-email'], 'email'],
    'email taken' => [['email' => 'TAKEN@example.com'], 'email'],
    'short password' => [['password' => 'short'], 'password'],
    'unknown language' => [['locale' => 'fr'], 'locale'],
    'unknown timezone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
    'bad currency' => [['display_currency' => 'pounds'], 'display_currency'],
    'device without platform' => [['device_name' => 'Pixel'], 'platform'],
    'unknown platform' => [['device_name' => 'Pixel', 'platform' => 'windows'], 'platform'],
]);

it('sends a verification link that opens the web app in the user\'s language', function (string $locale, string $link) {
    Notification::fake();
    config(['product.web_url' => 'https://app.example.test']);
    $user = User::factory()->unverified()->create(['locale' => $locale]);

    app(SendEmailVerification::class)->handle($user);

    Notification::assertSentTo($user, VerifyEmailNotification::class, fn (VerifyEmailNotification $mail): bool => str_starts_with($mail->url, $link));
})->with([
    ['ar', 'https://app.example.test/auth/verify-email?token='],
    ['en', 'https://app.example.test/en/auth/verify-email?token='],
]);

it('puts the prefix on the other language when the web app has another default', function () {
    config(['product.web_url' => 'https://app.example.test', 'product.web_default_locale' => 'en']);

    expect(WebLink::to('/invites/abc', 'en'))->toBe('https://app.example.test/invites/abc')
        ->and(WebLink::to('/invites/abc', 'ar'))->toBe('https://app.example.test/ar/invites/abc')
        // A language the web app does not have opens in its default.
        ->and(WebLink::to('/invites/abc', 'fr'))->toBe('https://app.example.test/invites/abc');
});

it('writes the verification email in the language of the user', function (string $locale, string $subject) {
    config(['app.name' => 'Wallet', 'product.web_url' => 'https://app.example.test']);
    $user = User::factory()->unverified()->create(['locale' => $locale]);

    $before = app()->getLocale();

    $user->notifyNow(new VerifyEmailNotification('https://app.example.test/auth/verify-email?token=abc'));

    $sent = app('mailer')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1);
    $email = $sent[0]->getOriginalMessage();
    $html = (string) $email->getHtmlBody();

    expect($email->getSubject())->toBe($subject)
        ->and($html)->toContain('https://app.example.test/auth/verify-email?token=abc')
        ->and($html)->toContain('Wallet')
        ->and($html)->toContain($locale === 'ar' ? 'dir="rtl"' : 'dir="ltr"')
        // The request language is untouched by sending an email in another one.
        ->and(app()->getLocale())->toBe($before);
})->with([
    'English' => ['en', 'Confirm your email address'],
    'Arabic' => ['ar', 'أكّد بريدك الإلكتروني'],
]);

it('confirms the email with the token from the link, signed in or not', function () {
    $user = User::factory()->unverified()->create();
    $token = EmailVerificationToken::for($user);

    fresh()->postJson('/api/v1/auth/email/verify', ['token' => $token])
        ->assertOk()->assertContract()->assertJsonPath('data.email_verified', true);

    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    // The link keeps answering the same way when it is opened twice.
    fresh()->postJson('/api/v1/auth/email/verify', ['token' => $token])->assertOk();
});

it('refuses a verification token that is wrong, expired or for an older email', function () {
    $user = User::factory()->unverified()->create();
    $token = EmailVerificationToken::for($user);

    fresh()->postJson('/api/v1/auth/email/verify', ['token' => $token.'x'])
        ->assertApiError(422, 'verification_link_invalid')->assertContract();
    fresh()->postJson('/api/v1/auth/email/verify', [])->assertValidationFailed(['token']);

    $user->update(['email' => 'changed@example.com']);
    fresh()->postJson('/api/v1/auth/email/verify', ['token' => $token])->assertApiError(422, 'verification_link_invalid');

    $user->update(['email' => 'again@example.com']);
    $old = EmailVerificationToken::for($user);
    $this->travel(49)->hours();
    fresh()->postJson('/api/v1/auth/email/verify', ['token' => $old])->assertApiError(422, 'verification_link_invalid');
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
});

it('sends the verification link again, only while it is needed', function () {
    Notification::fake();
    $user = signedInBrowser(User::factory()->unverified()->create());

    fresh()->postJson('/api/v1/auth/email/resend')->assertNoContent()->assertContract();
    Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);

    $user->forceFill(['email_verified_at' => now()])->save();
    fresh()->postJson('/api/v1/auth/email/resend')->assertNoContent();
    Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);

    asSomebodyNew()->postJson('/api/v1/auth/email/resend')->assertApiError(401, 'unauthenticated')->assertContract();
});
