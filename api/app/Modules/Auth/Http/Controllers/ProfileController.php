<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\UpdateProfile;
use App\Modules\Auth\Http\Requests\UpdateProfileRequest;
use App\Modules\Auth\Http\Resources\UserResource;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;

final class ProfileController
{
    public function show(Request $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        return new UserResource($user);
    }

    public function update(UpdateProfileRequest $request, UpdateProfile $update): UserResource
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{name?: string, phone?: string|null, locale?: string, display_currency?: string, timezone?: string, password?: string} $data */
        $data = $request->safe()->except(['current_password']);

        return new UserResource($update->handle($request, $user, $data));
    }
}
