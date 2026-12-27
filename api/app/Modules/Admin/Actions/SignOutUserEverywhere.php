<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Actions\SignOutEverywhere;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/** Signs a user out of every browser and every mobile device, as the Auth module does it, and keeps who decided that. */
final class SignOutUserEverywhere
{
    public function __construct(private readonly SignOutEverywhere $signOut, private readonly AdminAudit $audit) {}

    /** @return int how many devices were signed out */
    public function handle(?User $admin, User $user, bool $audited = true): int
    {
        return DB::transaction(function () use ($admin, $user, $audited): int {
            $devices = $this->signOut->handle($user);
            if ($audited) {
                $this->audit->record($admin, 'user.signed_out_everywhere', $user, ['devices' => $devices]);
            }

            return $devices;
        });
    }
}
