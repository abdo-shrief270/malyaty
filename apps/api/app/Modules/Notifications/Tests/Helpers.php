<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Notifications\Actions\MakeReminders;
use App\Modules\Notifications\Actions\Notify;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;
use Pest\TestSuite;

require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';
require_once __DIR__.'/../../Invoicing/Tests/Helpers.php';

/** Both kinds of push are set up, and no request leaves: Firebase takes everything unless the test says otherwise. */
function pushIsSetUp(array $answers = []): void
{
    static $keys = null, $private = null, $public = null;
    $keys ??= VAPID::createVapidKeys();
    if ($private === null) {
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pair, $private);
        $public = openssl_pkey_get_details($pair)['key'];
    }
    config([
        'notifications.web_push' => ['public_key' => $keys['publicKey'], 'private_key' => $keys['privateKey'], 'subject' => 'mailto:push@example.com'],
        'notifications.fcm' => [
            'service_account' => base64_encode(json_encode(['project_id' => 'money-test', 'client_email' => 'push@money-test.iam.gserviceaccount.com', 'private_key' => $private])),
            'sender_id' => '123', 'api_key' => 'public-key', 'android_app_id' => '1:123:android:abc', 'ios_app_id' => null,
        ],
        'tests.fcm_public_key' => $public,
    ]);
    // A second call in a test starts afresh.
    Http::swap(new Factory(app('events')));
    Http::preventStrayRequests();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'google-token', 'expires_in' => 3599]),
        'fcm.googleapis.com/v1/*' => Http::response(['name' => 'projects/money-test/messages/1']),
        ...$answers,
    ]);
}

/** A signed-in phone of the user that gets push. */
function phoneOf(User $user, string $language = 'en', ?string $token = null): PushDevice
{
    $token ??= 'phone-'.Str::random(20);
    $device = UserDevice::query()->create([
        'user_id' => $user->id, 'platform' => 'android', 'name' => 'Pixel', 'last_seen_at' => now(), 'token_id' => $user->createToken('Pixel')->accessToken->getKey(),
    ]);

    return PushDevice::query()->create([
        'user_id' => $user->id, 'user_device_id' => $device->id, 'kind' => 'fcm', 'address' => $token, 'address_hash' => PushDevice::hash($token), 'language' => $language,
    ]);
}

/** @return list<array{token: string, title: string, body: string|null, data: array<string, string>}> what went to Firebase */
function pushed(): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), '/messages:send'))->map(fn (array $pair) => [
        'token' => $pair[0]['message']['token'], 'title' => $pair[0]['message']['notification']['title'], 'body' => $pair[0]['message']['notification']['body'] ?? null, 'data' => $pair[0]['message']['data'],
    ])->values()->all();
}

/** @return list<string> the kinds the user was told about, the first one first */
function toldTo(Workspace $workspace, User $user): array
{
    return Tenants::within($workspace, fn () => Notification::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('type')->pluck('type')->all());
}

/** What the list says to the user. */
function listFor(User $user, Workspace $workspace, string $language = 'en', string $query = ''): array
{
    return Tenants::as(TestSuite::getInstance()->test, $user, $workspace)->withHeader('Accept-Language', $language)
        ->getJson('/api/v1/notifications'.$query)->assertOk()->assertContract()->json('data');
}

function remind(Workspace $workspace): void
{
    Tenants::within($workspace, fn () => app(MakeReminders::class)->handle());
}

function tell(Workspace $workspace, string $type, string $subjectId, string $on, ?string $except = null): void
{
    Tenants::within($workspace, fn () => app(Notify::class)->handle($type, $subjectId, $on, $except));
}

/** What the queue does when the time of the waiting ones has come. The queue of the tests knows no delay. */
function deliverWaiting(Workspace $workspace): void
{
    Tenants::within($workspace, function (): void {
        foreach (Notification::query()->whereNotNull('deliver_at')->orderBy('id')->pluck('id') as $id) {
            DeliverNotification::dispatchSync($id);
        }
    });
}

function setPreference(User $user, Workspace $workspace, array $change): void
{
    Tenants::as(TestSuite::getInstance()->test, $user, $workspace)->putJson('/api/v1/notification-preferences', $change)->assertOk()->assertContract();
}
