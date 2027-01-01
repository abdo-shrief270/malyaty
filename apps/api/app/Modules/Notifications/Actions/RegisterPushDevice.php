<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Notifications\Models\PushDevice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * From now on this session or token gets push at this address, and no other one does: an address is one device, and whoever
 * used it before signed out of it, perhaps without a network. Outside of every workspace, so there is no activity log for it.
 */
final class RegisterPushDevice
{
    /** Laravel's own for the cookie, in minutes, when `auth.guards.web.remember` does not say otherwise. */
    private const int REMEMBERED_MINUTES = 576000;

    /**
     * @param  array{kind: string, address: string, keys: array{p256dh: string, auth: string}|null, language: string}  $fields
     * @param  bool  $isRemembered  the person chose to stay signed in on this browser
     */
    public function handle(User $user, UserDevice $device, array $fields, bool $isRemembered = false): PushDevice
    {
        try {
            return $this->save($user, $device, $fields, $isRemembered);
        } catch (UniqueConstraintViolationException) {
            // The same one came twice at once; now it is there.
            return $this->save($user, $device, $fields, $isRemembered);
        }
    }

    /**
     * @param  array{kind: string, address: string, keys: array{p256dh: string, auth: string}|null, language: string}  $fields
     */
    private function save(User $user, UserDevice $device, array $fields, bool $isRemembered): PushDevice
    {
        return DB::transaction(function () use ($user, $device, $fields, $isRemembered): PushDevice {
            $hash = PushDevice::hash($fields['address']);
            $known = PushDevice::query()->where('address_hash', $hash)->lockForUpdate()->first();
            if ($known !== null && $known->user_id !== $user->id) {
                // A new row, so that what is on its way to the other person finds nothing.
                $known->delete();
                $known = null;
            }
            PushDevice::query()->where('user_device_id', $device->id)->where('address_hash', '!=', $hash)->delete();

            $known ??= new PushDevice(['user_id' => $user->id, 'address' => $fields['address'], 'address_hash' => $hash]);
            $known->fill([
                'user_device_id' => $device->id, 'kind' => $fields['kind'], 'keys' => $fields['keys'], 'language' => $fields['language'],
                // The cookie is as old as the device: both come from the sign-in, and it is never made longer.
                'remembered_until' => $isRemembered ? $device->created_at->addMinutes((int) config('auth.guards.web.remember', self::REMEMBERED_MINUTES)) : null,
            ])->save();

            return $known->setRelation('userDevice', $device);
        });
    }
}
