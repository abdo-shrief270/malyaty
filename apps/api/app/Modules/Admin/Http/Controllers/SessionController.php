<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\StartImpersonation;
use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Admin\Support\PanelSections;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SessionController
{
    /** Who the admin is and what the panel shows. Reaching this at all is the answer to "may I open the panel?". */
    public function show(Request $request, TwoFactor $twoFactor, PanelSections $sections): JsonResponse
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
            'sections' => $sections->all(),
            'impersonation' => [
                'minutes' => StartImpersonation::minutes(),
                'reason_min_length' => StartImpersonation::REASON_MIN,
                'reason_max_length' => StartImpersonation::REASON_MAX,
            ],
        ]]);
    }
}
