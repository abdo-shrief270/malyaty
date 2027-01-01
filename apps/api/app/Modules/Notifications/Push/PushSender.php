<?php

namespace App\Modules\Notifications\Push;

use App\Modules\Notifications\Models\PushDevice;

/** Sends one message to one device, and forgets the device when its address is gone. */
final class PushSender
{
    public function __construct(private readonly WebPush $web, private readonly Fcm $fcm) {}

    public function isAvailable(string $kind): bool
    {
        return $kind === PushDevice::WEB ? $this->web->publicKey() !== null : $this->fcm->options() !== null;
    }

    /** @throws PushFailed when it is worth another try */
    public function send(PushDevice $device, PushMessage $message): void
    {
        if (! $this->isAvailable($device->kind)) {
            return;
        }
        try {
            $device->kind === PushDevice::WEB ? $this->web->send($device, $message) : $this->fcm->send($device, $message);
        } catch (DeviceGone) {
            // Only while it has this address: it may have sent a new one in the meantime.
            PushDevice::query()->whereKey($device->id)->where('address_hash', $device->address_hash)->delete();

            return;
        }
        PushDevice::query()->whereKey($device->id)->update(['last_used_at' => now()]);
    }
}
