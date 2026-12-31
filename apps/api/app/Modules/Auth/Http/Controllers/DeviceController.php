<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\RevokeDevice;
use App\Modules\Auth\Http\Resources\DeviceResource;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class DeviceController
{
    /** Every browser session and mobile device that is signed in. A short list, so it is not paged. */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return DeviceResource::collection(
            $user->devices()->whereNull('revoked_at')->orderByDesc('last_seen_at')->orderByDesc('id')->get(),
        );
    }

    public function destroy(Request $request, string $id, RevokeDevice $revoke): Response
    {
        /** @var User $user */
        $user = $request->user();
        $revoke->handle($user->devices()->whereNull('revoked_at')->findOrFail($id));

        return response()->noContent();
    }
}
