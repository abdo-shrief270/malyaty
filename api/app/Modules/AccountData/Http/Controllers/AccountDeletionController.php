<?php

namespace App\Modules\AccountData\Http\Controllers;

use App\Modules\AccountData\Actions\DeleteAccount;
use App\Modules\AccountData\Http\Requests\DeleteAccountRequest;
use App\Modules\AccountData\Support\UserWorkspaces;
use App\Modules\Auth\Actions\SignOut;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AccountDeletionController
{
    /** What deleting the account would do, for the page that asks for it. */
    public function show(Request $request, UserWorkspaces $workspaces): JsonResponse
    {
        $user = self::user($request);

        return response()->json(['data' => [
            'days' => (int) config('product.deletion_days'),
            'owned' => $workspaces->owned($user)->map(fn (WorkspaceMember $member): array => [
                'id' => $member->workspace_id,
                'name' => $member->workspace->name,
                'other_members' => (int) $member->getAttribute('other_members'),
            ])->values()->all(),
            'joined' => $workspaces->joined($user)->map(fn (WorkspaceMember $member): array => [
                'id' => $member->workspace_id,
                'name' => $member->workspace->name,
            ])->values()->all(),
        ]]);
    }

    public function destroy(DeleteAccountRequest $request, DeleteAccount $delete, SignOut $signOut): Response
    {
        $user = self::user($request);
        $delete->handle($user);
        // This browser too, right away: the others find out with their next request.
        $signOut->handle($request, $user);

        return response()->noContent();
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
