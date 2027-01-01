<?php

namespace App\Modules\Notifications\Push;

use App\Modules\Notifications\Models\PushDevice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\VAPID;
use Throwable;

/**
 * Push to browsers (RFC 8030, 8291 and 8292). The library encrypts and signs; the request itself is made here, with short
 * timeouts and without following a redirect.
 */
final class WebPush
{
    /** The key a browser asks for push with, or null when no usable pair is set. */
    public function publicKey(): ?string
    {
        return $this->vapid() === null ? null : rtrim((string) config('notifications.web_push.public_key'), '=');
    }

    /**
     * @throws DeviceGone
     * @throws PushFailed
     */
    public function send(PushDevice $device, PushMessage $message): void
    {
        $vapid = $this->vapid();
        $keys = $device->keys;
        // Checked again: the list of hosts can have changed since it was registered.
        if ($vapid === null || $keys === null || ! WebPushAddress::isAllowed($device->address)) {
            throw new DeviceGone;
        }

        try {
            $encoding = ContentEncoding::aes128gcm;
            // Always of one length, so that not even the length says something.
            $padded = Encryption::padPayload($this->payload($message), Encryption::MAX_COMPATIBILITY_PAYLOAD_LENGTH, $encoding);
            $sealed = Encryption::encrypt($padded, $keys['p256dh'], $keys['auth'], $encoding);
            $body = Encryption::getContentCodingHeader($sealed['salt'], $sealed['localPublicKey'], $encoding).$sealed['cipherText'];
            $audience = 'https://'.parse_url($device->address, PHP_URL_HOST);
            $authorization = VAPID::getVapidHeaders($audience, $vapid['subject'], $vapid['publicKey'], $vapid['privateKey'], $encoding)['Authorization'];
        } catch (Throwable $e) {
            throw new PushFailed('A web push message could not be encrypted ('.$e::class.').');
        }

        try {
            $response = Http::withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->withHeaders(['Authorization' => $authorization, 'Content-Encoding' => $encoding->value, 'TTL' => (string) config('notifications.push_ttl'), 'Urgency' => 'normal'])
                ->withBody($body, 'application/octet-stream')
                ->post($device->address);
        } catch (ConnectionException) {
            throw new PushFailed('A push service of a browser could not be reached.');
        }

        if (in_array($response->status(), [404, 410], true)) {
            throw new DeviceGone;
        }
        if (! $response->successful()) {
            throw new PushFailed("A push service of a browser answered {$response->status()}.");
        }
    }

    private function payload(PushMessage $message): string
    {
        return json_encode([
            'id' => $message->id,
            'workspace_id' => $message->workspaceId,
            // The longest names there are would not fit into what every push service takes.
            'title' => mb_strimwidth($message->title, 0, 200, '…'),
            'body' => $message->body === null ? null : mb_strimwidth($message->body, 0, 300, '…'),
            'lang' => $message->language,
            'target' => $message->target,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{subject: string, publicKey: string, privateKey: string}|null
     */
    private function vapid(): ?array
    {
        [$public, $private] = [config('notifications.web_push.public_key'), config('notifications.web_push.private_key')];
        if (! is_string($public) || ! is_string($private)) {
            return null;
        }
        try {
            return VAPID::validate(['subject' => (string) (config('notifications.web_push.subject') ?? config('product.web_url')), 'publicKey' => $public, 'privateKey' => $private]);
        } catch (Throwable) {
            return null;
        }
    }
}
