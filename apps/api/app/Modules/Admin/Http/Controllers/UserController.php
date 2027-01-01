<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\ChangeUserNote;
use App\Modules\Admin\Actions\RestoreUser;
use App\Modules\Admin\Actions\RevokeUserDevice;
use App\Modules\Admin\Actions\SignOutUserEverywhere;
use App\Modules\Admin\Actions\SuspendUser;
use App\Modules\Admin\Http\Requests\ChangeUserNoteRequest;
use App\Modules\Admin\Http\Requests\ListUsersRequest;
use App\Modules\Admin\Http\Requests\ReasonRequest;
use App\Modules\Admin\Http\Resources\AdminUserResource;
use App\Modules\Admin\Models\UserNote;
use App\Modules\Admin\Support\UserList;
use App\Modules\Admin\Support\WorkspaceFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class UserController
{
    public function __construct(private readonly WorkspaceFacts $facts) {}

    public function index(ListUsersRequest $request, UserList $users): JsonResponse
    {
        return CursorPage::respond($users->query($request->filters()), $request, AdminUserResource::class);
    }

    public function show(string $id): AdminUserResource
    {
        return $this->detail($this->user($id));
    }

    public function suspend(ReasonRequest $request, string $id, SuspendUser $suspend): AdminUserResource
    {
        $user = $this->user($id);
        $suspend->handle($this->admin($request), $user, $request->reason());

        return $this->detail($user);
    }

    public function restore(Request $request, string $id, RestoreUser $restore): AdminUserResource
    {
        $user = $this->user($id);
        $restore->handle($this->admin($request), $user);

        return $this->detail($user);
    }

    public function changeNote(ChangeUserNoteRequest $request, string $id, ChangeUserNote $change): AdminUserResource
    {
        $user = $this->user($id);
        $change->handle($this->admin($request), $user, $request->note());

        return $this->detail($user);
    }

    public function signOut(Request $request, string $id, SignOutUserEverywhere $signOut): AdminUserResource
    {
        $user = $this->user($id);
        $devices = $signOut->handle($this->admin($request), $user);

        return $this->detail($user)->additional(['meta' => ['devices' => $devices]]);
    }

    public function revokeDevice(Request $request, string $id, string $device, RevokeUserDevice $revoke): Response
    {
        $revoke->handle($this->admin($request), $this->user($id), UserDevice::query()->findOrFail($device));

        return response()->noContent();
    }

    /** Suspended users are found too: the panel is where they are restored. Not the row a deleted account leaves behind. */
    private function user(string $id): User
    {
        return User::withTrashed()->whereNull('purged_at')->findOrFail($id);
    }

    private function detail(User $user): AdminUserResource
    {
        return (new AdminUserResource($user))->withDetails(
            $this->facts->membershipsOf($user),
            $user->devices()->whereNull('revoked_at')->orderByDesc('last_seen_at')->orderByDesc('id')->get(),
            UserNote::query()->with('updatedBy')->where('user_id', $user->id)->first(),
        );
    }

    private function admin(Request $request): User
    {
        /** @var User $admin */
        $admin = $request->user();

        return $admin;
    }
}
