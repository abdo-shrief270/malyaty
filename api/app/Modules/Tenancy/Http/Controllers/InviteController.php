<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Actions\AcceptInvite;
use App\Modules\Tenancy\Http\Resources\InvitationResource;
use App\Modules\Tenancy\Http\Resources\WorkspaceResource;
use Illuminate\Http\Request;

/** The two routes behind an invitation link. Neither has a workspace header: the token names the workspace. */
final class InviteController
{
    /** Open to guests, so the web app can say who invites to what before asking to sign in. */
    public function show(string $token, AcceptInvite $invites): InvitationResource
    {
        return new InvitationResource($invites->find($token) ?? throw ApiException::notFound());
    }

    public function accept(Request $request, string $token, AcceptInvite $accept): WorkspaceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new WorkspaceResource($accept->handle($user, $token));
    }
}
