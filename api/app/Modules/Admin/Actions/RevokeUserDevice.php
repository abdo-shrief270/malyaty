<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Actions\RevokeDevice;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** Signs one device of a user out, as the user could from their own devices screen. */
final class RevokeUserDevice
{
    public function __construct(private readonly RevokeDevice $revoke, private readonly AdminAudit $audit) {}

    public function handle(User $admin, User $user, UserDevice $device): void
    {
        // A device of somebody else, or one that is signed out already, is not there to sign out.
        if ($device->user_id !== $user->id || $device->revoked_at !== null) {
            throw ApiException::notFound();
        }

        DB::transaction(function () use ($admin, $user, $device): void {
            $this->revoke->handle($device);
            $this->audit->record($admin, 'user.device_revoked', $user, ['device' => $device->name, 'platform' => $device->platform]);
        });
    }
}
