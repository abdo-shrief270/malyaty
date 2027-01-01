<?php

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\PushFailed;
use App\Modules\Notifications\Push\PushMessage;
use App\Modules\Notifications\Push\PushSender;
use App\Modules\Notifications\Push\WebPush;
use App\Modules\Notifications\Push\WebPushAddress;
use App\Modules\Tenancy\Testing\Tenants;
use Base64Url\Base64Url;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Admin/Tests/Helpers.php';

const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc:DEF_123-4';

/** @return array{OpenSSLAsymmetricKey, string, string} what only the browser knows, and the two keys it hands out */
function browserKeys(): array
{
    $pair = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ec = openssl_pkey_get_details($pair)['ec'];
    $point = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

    return [$pair, Base64Url::encode($point), Base64Url::encode(random_bytes(16))];
}

function webDevice(array $data = []): array
{
    [, $p256dh, $auth] = browserKeys();

    return ['kind' => 'web', 'endpoint' => ENDPOINT, 'keys' => ['p256dh' => $p256dh, 'auth' => $auth], 'language' => 'en', ...$data];
}

beforeEach(fn () => pushIsSetUp());

it('says what there is to ask push with', function () {
    signInToWeb(User::factory()->create());
    $data = panel()->getJson('/api/v1/push-config')->assertOk()->assertContract()->json('data');
    expect($data)->toBe(['web' => ['public_key' => config('notifications.web_push.public_key')],
        'fcm' => ['project_id' => 'money-test', 'sender_id' => '123', 'api_key' => 'public-key', 'android_app_id' => '1:123:android:abc', 'ios_app_id' => null]]);

    config(['notifications.web_push.private_key' => null, 'notifications.fcm.service_account' => null]);
    expect(panel()->getJson('/api/v1/push-config')->assertOk()->assertContract()->json('data'))->toBe(['web' => null, 'fcm' => null]);
    panel()->postJson('/api/v1/push-devices', webDevice())->assertApiError(409, 'push_unavailable')->assertContract();
    panel()->postJson('/api/v1/push-devices', ['kind' => 'fcm', 'token' => 'abc', 'language' => 'ar'])->assertApiError(409, 'push_unavailable')->assertContract();
    config(['notifications.web_push.private_key' => 'not a key', 'notifications.fcm.service_account' => '{"project_id": "../x"}']);
    expect(panel()->getJson('/api/v1/push-config')->json('data'))->toBe(['web' => null, 'fcm' => null]);
});

it('keeps an address once, encrypted, and never shows it', function () {
    $user = signInToWeb(User::factory()->create());
    $body = webDevice();
    $first = panel()->postJson('/api/v1/push-devices', $body)->assertOk()->assertContract();
    expect($first->json('data'))->toMatchArray(['kind' => 'web', 'is_current' => true, 'last_used_at' => null])
        ->and($first->content())->not->toContain('fcm.googleapis.com');
    $again = panel()->postJson('/api/v1/push-devices', [...$body, 'language' => 'ar'])->assertOk();
    expect($again->json('data.id'))->toBe($first->json('data.id'));

    $row = DB::table('push_devices')->sole();
    expect($row->language)->toBe('ar')->and($row->address.$row->keys)->not->toContain('googleapis')->not->toContain($body['keys']['auth']);
    expect(panel()->getJson('/api/v1/push-devices')->assertOk()->assertContract()->json('data'))->toHaveCount(1);

    // A new address of the same browser takes the place of the old one.
    panel()->postJson('/api/v1/push-devices', webDevice(['endpoint' => ENDPOINT.'new']))->assertOk();
    expect(PushDevice::query()->sole()->address)->toBe(ENDPOINT.'new');

    // A phone of the same person, and its own removal.
    $token = deviceTokenOf($user);
    adminNewVisitor()->withToken($token)->postJson('/api/v1/push-devices', ['kind' => 'fcm', 'token' => 'phone-token', 'language' => 'en'])->assertOk()->assertContract();
    Auth::forgetGuards();
    $list = adminTest()->withToken($token)->getJson('/api/v1/push-devices')->assertOk()->json('data');
    expect(array_column($list, 'is_current', 'kind'))->toBe(['fcm' => true, 'web' => false]);
    Auth::forgetGuards();
    adminTest()->withToken($token)->deleteJson("/api/v1/push-devices/{$list[1]['id']}")->assertNoContent();
    expect(PushDevice::query()->sole()->kind)->toBe('fcm');
});

it('moves an address to whoever registers it last', function () {
    signInToWeb(User::factory()->create());
    $body = webDevice();
    $old = panel()->postJson('/api/v1/push-devices', $body)->assertOk()->json('data.id');
    $second = signInToWeb(User::factory()->create());
    $new = panel()->postJson('/api/v1/push-devices', $body)->assertOk()->json('data.id');

    // Another id, so that what is on its way to the first one finds nothing.
    expect($new)->not->toBe($old)->and(PushDevice::query()->sole()->user_id)->toBe($second->id);
});

it('ends with signing out', function () {
    $user = signInToWeb(User::factory()->create());
    panel()->postJson('/api/v1/push-devices', webDevice())->assertOk();
    panel()->postJson('/api/v1/auth/logout')->assertNoContent();
    expect(PushDevice::query()->live()->count())->toBe(0);
    signInToWeb($user);
    expect(panel()->getJson('/api/v1/push-devices')->assertOk()->json('data'))->toBe([]);

    panel()->postJson('/api/v1/push-devices', webDevice())->assertOk();
    $user->devices()->whereNull('revoked_at')->update(['revoked_at' => now()]); // As a new password does, in one statement.
    expect(PushDevice::query()->live()->count())->toBe(0)->and(PushDevice::query()->ended()->count())->toBe(1);
});

it('stops with a session that ran out, where the person did not stay signed in', function () {
    Carbon::setTestNow('2027-01-10 08:00:00');
    $user = signInToWeb(User::factory()->create());
    panel()->postJson('/api/v1/push-devices', webDevice())->assertOk()->assertContract()->assertJsonPath('data.is_lasting', false);
    Carbon::setTestNow(now()->addMinutes(config('session.lifetime'))->subSecond());
    expect(PushDevice::query()->live()->count())->toBe(1);

    Carbon::setTestNow(now()->addMinutes(2));
    expect(PushDevice::query()->live()->count())->toBe(0);
    signInToWeb($user);
    expect(panel()->getJson('/api/v1/push-devices')->assertOk()->json('data'))->toBe([]);
    // `last_seen_at` is some minutes behind, so the session may go on: then push does too.
    $this->artisan('notifications:run')->assertSuccessful();
    expect(PushDevice::query()->count())->toBe(1);
    Carbon::setTestNow(now()->addMinutes(10));
    $this->artisan('notifications:run')->assertSuccessful();
    expect(PushDevice::query()->count())->toBe(0);
});

it('goes on without a session as long as the browser stays signed in', function () {
    Carbon::setTestNow('2027-01-10 08:00:00');
    $user = User::factory()->create();
    adminNewVisitor();
    $name = Auth::guard('web')->getRecallerName();
    $cookie = panel()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])->assertOk()->getCookie($name)->getValue();
    $lasting = fn () => panel()->withCredentials()->withCookie($name, $cookie);
    $body = webDevice();
    $lasting()->postJson('/api/v1/push-devices', $body)->assertOk()->assertContract()->assertJsonPath('data.is_lasting', true);

    Carbon::setTestNow('2027-06-10 08:00:00');
    $this->artisan('notifications:run')->assertSuccessful();
    expect(PushDevice::query()->live()->count())->toBe(1);
    // The cookie ends after 400 days, and nobody can come back with it.
    Carbon::setTestNow('2028-02-15 08:00:00');
    expect(PushDevice::query()->live()->count())->toBe(0);

    // The same browser, signed in only for now.
    Carbon::setTestNow('2027-06-10 08:00:00');
    $this->defaultCookies = [];
    signInToWeb($user);
    panel()->postJson('/api/v1/push-devices', $body)->assertOk()->assertJsonPath('data.is_lasting', false);
    Carbon::setTestNow('2027-06-11 08:00:00');
    expect(PushDevice::query()->live()->count())->toBe(0);
});

it('lasts on a phone until its token ends', function () {
    Carbon::setTestNow('2027-01-10 08:00:00');
    $token = deviceTokenOf(User::factory()->create());
    adminNewVisitor()->withToken($token)->postJson('/api/v1/push-devices', ['kind' => 'fcm', 'token' => 'phone-token', 'language' => 'en'])->assertOk()->assertContract()->assertJsonPath('data.is_lasting', true);
    Carbon::setTestNow('2029-01-10 08:00:00');
    expect(PushDevice::query()->live()->count())->toBe(1);
});

it('is nobody else\'s', function () {
    $stranger = signInToWeb(User::factory()->create());
    $phone = phoneOf(User::factory()->create());
    Queue::fake();
    panel()->deleteJson("/api/v1/push-devices/{$phone->id}")->assertNotFound()->assertContract();
    panel()->postJson("/api/v1/push-devices/{$phone->id}/test")->assertNotFound()->assertContract();
    Queue::assertNothingPushed();
    expect(panel()->getJson('/api/v1/push-devices')->json('data'))->toBe([]);
    adminNewVisitor()->getJson('/api/v1/push-devices')->assertUnauthorized()->assertContract();
    expect($stranger->exists)->toBeTrue();
});

it('takes no device without a session or token of its own', function () {
    $workspace = Tenants::workspace();
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/push-devices', webDevice())->assertApiError(403, 'forbidden')->assertContract();
});

it('registers nothing while support acts as somebody', function () {
    asSuperAdmin();
    $user = User::factory()->create();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => 'They asked for help'])->assertCreated();
    panel()->postJson('/api/v1/push-devices', webDevice())->assertApiError(403, 'impersonation_forbidden')->assertContract();
    expect(PushDevice::query()->count())->toBe(0);
});

it('sends only to the push services of browsers', function (string $endpoint, bool $isAllowed) {
    expect(WebPushAddress::isAllowed($endpoint))->toBe($isAllowed);
    signInToWeb(User::factory()->create());
    $answer = panel()->postJson('/api/v1/push-devices', webDevice(['endpoint' => $endpoint]));
    $isAllowed ? $answer->assertOk() : $answer->assertValidationFailed(['endpoint'])->assertContract();
})->with([
    [ENDPOINT, true],
    ['https://fcm.googleapis.com:443/fcm/send/abc', true],
    ['https://updates.push.services.mozilla.com/wpush/v2/gAAA_b-c', true],
    ['https://web.push.apple.com/QGuQyavXutnMH', true],
    ['https://wns2-by3p.notify.windows.com/w/?token=BQYAAA%2bcd%3d', true],
    ['http://fcm.googleapis.com/fcm/send/abc', false],
    ['https://fcm.googleapis.com:8443/fcm/send/abc', false],
    ['https://fcm.googleapis.com.evil.test/abc', false],
    ['https://evil.test/fcm.googleapis.com', false],
    ['https://evilnotify.windows.com/w', false],
    ['https://user@fcm.googleapis.com/abc', false],
    ['https://fcm.googleapis.com@evil.test/abc', false],
    ['https://evil.test\\@fcm.googleapis.com/abc', false],
    ['https://evil.test#.push.apple.com/abc', false],
    ['https://evil.test?.push.apple.com/abc', false],
    ['https://169.254.169.254/latest/meta-data', false],
    ['https://localhost/abc', false],
    ['https://[::1]/abc', false],
    ["https://fcm.googleapis.com/abc\r\nHost: evil.test", false],
    ['https://fcm.googleapis.com', false],
    ['https://FCM.googleapis.com/abc', false],
    ['https://ｆcm.googleapis.com/abc', false],
    ['file:///etc/passwd', false],
]);

it('allows no line after an address', fn () => expect(WebPushAddress::isAllowed(ENDPOINT."\n"))->toBeFalse());

it('takes only keys a message can be encrypted with', function (Closure $keys) {
    signInToWeb(User::factory()->create());
    panel()->postJson('/api/v1/push-devices', webDevice(['keys' => $keys()]))->assertUnprocessable()->assertContract();
})->with([
    'no point of the curve' => fn () => ['p256dh' => Base64Url::encode("\x04".str_repeat('a', 64)), 'auth' => browserKeys()[2]],
    'too short' => fn () => ['p256dh' => Base64Url::encode("\x04abc"), 'auth' => browserKeys()[2]],
    'not base64' => fn () => ['p256dh' => '***', 'auth' => browserKeys()[2]],
    'a long secret' => fn () => ['p256dh' => browserKeys()[1], 'auth' => Base64Url::encode(random_bytes(32))],
    'nothing' => fn () => [],
    'a list' => fn () => ['p256dh' => ['x'], 'auth' => ['y']],
]);

it('encrypts for the one browser, and signs', function () {
    pushIsSetUp(['updates.push.services.mozilla.com/*' => Http::response('', 201)]);
    signInToWeb(User::factory()->create());
    [$private, $p256dh, $auth] = browserKeys();
    panel()->postJson('/api/v1/push-devices', webDevice(['endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/abc', 'keys' => ['p256dh' => $p256dh, 'auth' => $auth]]))->assertOk();
    $message = new PushMessage('01aaaaaaaaaaaaaaaaaaaaaaaa', '01bbbbbbbbbbbbbbbbbbbbbbbb', 'الإيجار مستحق اليوم', 'افتح', 'ar', ['kind' => 'scheduled_item', 'id' => '01cccccccccccccccccccccccc']);
    app(PushSender::class)->send(PushDevice::query()->sole(), $message);

    [$request] = Http::recorded()->last();
    expect($request->url())->toBe('https://updates.push.services.mozilla.com/wpush/v2/abc')->and($request->header('Content-Encoding'))->toBe(['aes128gcm'])->and($request->header('TTL'))->toBe(['43200']);

    // RFC 8291, done by hand as the browser does it.
    $body = $request->body();
    [$salt, $senderPoint, $sealed] = [substr($body, 0, 16), substr($body, 21, 65), substr($body, 86)];
    $sender = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$senderPoint)."\n-----END PUBLIC KEY-----");
    $shared = str_pad(openssl_pkey_derive($sender, $private), 32, "\0", STR_PAD_LEFT);
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".Base64Url::decode($p256dh).$senderPoint, Base64Url::decode($auth));
    $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($sealed, -16));
    expect(json_decode(rtrim($plain, "\0\x02"), true))->toBe(['id' => $message->id, 'workspace_id' => $message->workspaceId, 'title' => 'الإيجار مستحق اليوم', 'body' => 'افتح', 'lang' => 'ar', 'target' => $message->target]);

    preg_match('/^vapid t=([^.]+)\.([^.]+)\.[^,]+, k=(.+)$/', $request->header('Authorization')[0], $jwt);
    expect(json_decode(Base64Url::decode($jwt[2]), true))->toMatchArray(['aud' => 'https://updates.push.services.mozilla.com', 'sub' => 'mailto:push@example.com'])->and($jwt[3])->toBe(config('notifications.web_push.public_key'));
});

it('follows no redirect, and forgets a browser that is gone', function (int $status, bool $isGone) {
    pushIsSetUp(['web.push.apple.com/*' => Http::response('', $status, ['Location' => 'http://169.254.169.254/'])]);
    signInToWeb(User::factory()->create());
    panel()->postJson('/api/v1/push-devices', webDevice(['endpoint' => 'https://web.push.apple.com/abc']))->assertOk();
    $send = fn () => app(PushSender::class)->send(PushDevice::query()->sole(), new PushMessage('1', null, 'Hello', null, 'en', null));
    $isGone ? $send() : expect($send)->toThrow(PushFailed::class, "A push service of a browser answered {$status}.");
    expect(PushDevice::query()->count())->toBe($isGone ? 0 : 1);
    Http::assertSentCount(1);
})->with([[404, true], [410, true], [302, false], [429, false], [500, false]]);

it('checks the address again before it sends', function () {
    $phone = phoneOf(User::factory()->create());
    DB::table('push_devices')->where('id', $phone->id)->update(['kind' => 'web']);
    $phone->refresh()->update(['address' => 'https://10.0.0.1/admin', 'keys' => ['p256dh' => browserKeys()[1], 'auth' => browserKeys()[2]]]);
    app(PushSender::class)->send($phone, new PushMessage('1', null, 'Hello', null, 'en', null));
    Http::assertNothingSent();
    expect(PushDevice::query()->count())->toBe(0);
});

it('asks Google for a token with a signature, and keeps it encrypted', function () {
    $phone = phoneOf(User::factory()->create());
    $send = fn () => app(PushSender::class)->send($phone, new PushMessage('1', null, 'Hello', null, 'en', null));
    $send();
    $send();
    $tokens = Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://oauth2.googleapis.com'));
    expect($tokens)->toHaveCount(1);
    [$head, $claims, $signature] = explode('.', $tokens->first()[0]['assertion']);
    expect(openssl_verify("{$head}.{$claims}", Base64Url::decode($signature), config('tests.fcm_public_key'), OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(json_decode(Base64Url::decode($claims), true))->toMatchArray(['iss' => 'push@money-test.iam.gserviceaccount.com', 'aud' => 'https://oauth2.googleapis.com/token', 'scope' => 'https://www.googleapis.com/auth/firebase.messaging']);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer google-token') && $request->url() === 'https://fcm.googleapis.com/v1/projects/money-test/messages:send');
});

it('sends a try at any hour, and five an hour', function () {
    Carbon::setTestNow('2027-01-10 01:00:00');
    $user = signInToWeb(User::factory()->create());
    $phone = phoneOf($user, 'ar');
    foreach (range(1, 5) as $ignored) {
        panel()->postJson("/api/v1/push-devices/{$phone->id}/test")->assertStatus(202)->assertContract();
    }
    panel()->postJson("/api/v1/push-devices/{$phone->id}/test")->assertStatus(429)->assertContract();
    expect(pushed())->toHaveCount(5)->and(pushed()[0]['body'])->toBe('ستصلك تذكيراتك هنا.')->and(array_keys(pushed()[0]['data']))->toBe(['id']);
});

it('prints a pair of keys that works', function () {
    Artisan::call('notifications:keys');
    preg_match('/WEB_PUSH_PUBLIC_KEY=(\S+)\s+WEB_PUSH_PRIVATE_KEY=(\S+)/', Artisan::output(), $keys);
    config(['notifications.web_push' => ['public_key' => $keys[1], 'private_key' => $keys[2], 'subject' => null]]);
    expect(app(WebPush::class)->publicKey())->toBe($keys[1]);
});
