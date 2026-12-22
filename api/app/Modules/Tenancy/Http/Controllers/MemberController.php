<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Actions\InviteMember;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Actions\UpdateMember;
use App\Modules\Tenancy\Http\Requests\InviteMemberRequest;
use App\Modules\Tenancy\Http\Requests\UpdateMemberRequest;
use App\Modules\Tenancy\Http\Resources\MemberResource;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class MemberController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $this->context->authorize('tenancy.view');

        $query = WorkspaceMember::query()->with(['user', 'role']);
        $status = $request->query('filter');
        if (is_array($status) && is_string($status['status'] ?? null)) {
            $query->where('status', $status['status']);
        }

        return CursorPage::respond($query, $request, MemberResource::class);
    }

    public function show(string $id): MemberResource
    {
        $this->context->authorize('tenancy.view');

        return new MemberResource(WorkspaceMember::query()->with(['user', 'role'])->findOrFail($id));
    }

    public function invite(InviteMemberRequest $request, InviteMember $invite): JsonResponse
    {
        $this->context->authorize('tenancy.manage');
        /** @var User $user */
        $user = $request->user();

        $member = $invite->handle($user, $request->string('email')->toString(), $this->role($request->string('role_id')->toString()));

        return (new MemberResource($member->load('user')))->response()->setStatusCode(201);
    }

    public function update(UpdateMemberRequest $request, string $id, UpdateMember $update): MemberResource
    {
        $this->context->authorize('tenancy.manage');
        /** @var User $user */
        $user = $request->user();
        $member = WorkspaceMember::query()->with(['user', 'role'])->findOrFail($id);

        $role = $request->filled('role_id') ? $this->role($request->string('role_id')->toString()) : null;
        $status = $request->filled('status') ? $request->string('status')->toString() : null;

        return new MemberResource($update->handle($user, $member, $role, $status));
    }

    /** Removes a member or withdraws an invitation. A member may also take themself out: leaving needs no permission. */
    public function destroy(Request $request, string $id, RemoveMember $remove): Response
    {
        $member = WorkspaceMember::query()->with('role')->findOrFail($id);
        if ($member->user_id === null || $member->user_id !== $request->user()?->getAuthIdentifier()) {
            $this->context->authorize('tenancy.manage');
        }

        $remove->handle($member);

        return response()->noContent();
    }

    /** A system role or a custom role of this workspace. */
    private function role(string $id): Role
    {
        return Role::query()->with('permissions')->find($id) ?? throw ApiException::unprocessable('validation_failed', details: [
            'fields' => ['role_id' => [__('tenancy::errors.role_unknown')]],
        ]);
    }
}
