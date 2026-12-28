<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\StartImpersonation;
use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SessionController
{
    /** Every part of the panel. One list today: every super-admin may open all of them. */
    public const array SECTIONS = ['users', 'workspaces', 'plans', 'modules', 'audit_log'];

    /** Who the admin is and what the panel shows. Reaching this at all is the answer to "may I open the panel?". */
    public function show(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        return new JsonResponse(['data' => [
            'user' => UserRef::of($admin),
            'two_factor' => [
                'enabled' => $admin->hasTwoFactorEnabled(),
                'required' => SuperAdmins::twoFactorRequired(),
                // As the Auth module's `two-factor.recent` decides it: without two-factor there is nothing to prove.
                'recent' => ! $admin->hasTwoFactorEnabled() || $twoFactor->wasRecent($request, $admin),
            ],
            'sections' => self::SECTIONS,
            'impersonation' => [
                'minutes' => StartImpersonation::minutes(),
                'reason_min_length' => StartImpersonation::REASON_MIN,
                'reason_max_length' => StartImpersonation::REASON_MAX,
            ],
        ]]);
    }
}
