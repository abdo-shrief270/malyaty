<?php

namespace App\Modules\Notifications\Push;

use App\Modules\Notifications\Models\PushDevice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/** Push to the phone app through Firebase Cloud Messaging, HTTP v1. */
final class Fcm
{
    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * What the app starts Firebase with, or null when it is not set up. None of it is secret.
     *
     * @return array{project_id: string, sender_id: string, api_key: string, android_app_id: string|null, ios_app_id: string|null}|null
     */
    public function options(): ?array
    {
        $account = $this->account();
        /** @var array{sender_id: string|null, api_key: string|null, android_app_id: string|null, ios_app_id: string|null} $config */
        $config = config('notifications.fcm');
        if ($account === null || $config['sender_id'] === null || $config['api_key'] === null) {
            return null;
        }

        return [
            'project_id' => $account['project_id'], 'sender_id' => $config['sender_id'], 'api_key' => $config['api_key'],
            'android_app_id' => $config['android_app_id'], 'ios_app_id' => $config['ios_app_id'],
        ];
    }

    /**
     * @throws DeviceGone
     * @throws PushFailed
     */
    public function send(PushDevice $device, PushMessage $message): void
    {
        $account = $this->account() ?? throw new PushFailed('Firebase is not set up.');
        try {
            $response = Http::withToken($this->accessToken($account))->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send", ['message' => $this->message($device->address, $message)]);
        } catch (ConnectionException) {
            throw new PushFailed('Firebase could not be reached.');
        }
        if ($response->successful()) {
            return;
        }

        $code = collect((array) $response->json('error.details'))->pluck('errorCode')->filter()->first();
        // Not every 404: a wrong project says that, too, and would cost every phone its push.
        if ($code === 'UNREGISTERED') {
            throw new DeviceGone;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey($account));
        }

        throw new PushFailed("Firebase answered {$response->status()}".(is_string($code) && preg_match('/\A[A-Z_]{1,40}\z/', $code) === 1 ? " {$code}" : '').'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $token, PushMessage $message): array
    {
        $ttl = (int) config('notifications.push_ttl');

        return [
            'token' => $token,
            'notification' => array_filter(['title' => $message->title, 'body' => $message->body], is_string(...)),
            // Strings only.
            'data' => array_filter(['id' => $message->id, 'workspace_id' => $message->workspaceId, 'kind' => $message->target['kind'] ?? null, 'target_id' => $message->target['id'] ?? null], is_string(...)),
            'android' => ['priority' => 'HIGH', 'ttl' => "{$ttl}s", 'notification' => ['tag' => $message->id]],
            'apns' => [
                'headers' => ['apns-collapse-id' => $message->id, 'apns-expiration' => (string) (now()->getTimestamp() + $ttl)],
                'payload' => ['aps' => ['sound' => 'default']],
            ],
        ];
    }

    /**
     * An hour's token for the service account (RFC 7523), kept encrypted for most of it.
     *
     * @param  array{project_id: string, client_email: string, private_key: string}  $account
     */
    private function accessToken(array $account): string
    {
        $known = Cache::get($this->cacheKey($account));
        if (is_string($known)) {
            return Crypt::decryptString($known);
        }

        $now = now()->getTimestamp();
        $encode = fn (array $part): string => self::base64Url(json_encode($part, JSON_THROW_ON_ERROR));
        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode(['iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600]);
        $key = openssl_pkey_get_private($account['private_key']);
        if ($key === false || ! openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256) || ! is_string($signature)) {
            throw new PushFailed('The key of the Firebase service account cannot be read.');
        }

        try {
            $response = Http::asForm()->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.self::base64Url($signature)]);
        } catch (ConnectionException) {
            throw new PushFailed('Google could not be reached for a token.');
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            throw new PushFailed("Google gave no token for Firebase ({$response->status()}).");
        }
        Cache::put($this->cacheKey($account), Crypt::encryptString($token), max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string}  $account
     */
    private function cacheKey(array $account): string
    {
        return 'notifications:fcm-token:'.hash('sha256', $account['client_email'].$account['private_key']);
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string}|null
     */
    private function account(): ?array
    {
        $raw = config('notifications.fcm.service_account');
        if (! is_string($raw)) {
            return null;
        }
        $json = str_starts_with(ltrim($raw), '{') ? $raw : (string) base64_decode($raw, true);
        $account = json_decode($json, true);
        if (! is_array($account)) {
            return null;
        }
        [$project, $email, $key] = [$account['project_id'] ?? null, $account['client_email'] ?? null, $account['private_key'] ?? null];

        return is_string($project) && preg_match('/\A[a-z0-9-]+\z/', $project) === 1 && is_string($email) && is_string($key)
            ? ['project_id' => $project, 'client_email' => $email, 'private_key' => $key]
            : null;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
