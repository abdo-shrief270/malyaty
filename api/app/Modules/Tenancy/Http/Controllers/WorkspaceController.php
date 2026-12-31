<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Actions\CreateWorkspace;
use App\Modules\Tenancy\Actions\DeleteWorkspace;
use App\Modules\Tenancy\Actions\UpdateWorkspace;
use App\Modules\Tenancy\Http\Requests\StoreWorkspaceRequest;
use App\Modules\Tenancy\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\Tenancy\Http\Resources\WorkspaceResource;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class WorkspaceController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /** The workspaces the user is an active member of. A user-level read: no workspace header. */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $memberships = $this->context->withoutTenancy(
            fn () => WorkspaceMember::query()
                ->where('user_id', $user->id)
                ->where('status', WorkspaceMember::ACTIVE)
                ->whereHas('workspace')
                ->with(['workspace', 'role'])
                ->get()
                ->sortBy(fn (WorkspaceMember $member) => $member->workspace->created_at)
                ->values(),
        );

        return WorkspaceResource::collection($memberships);
    }

    public function store(StoreWorkspaceRequest $request, CreateWorkspace $create): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{type: string, persona?: string|null, name: string, base_currency?: string|null, country?: string|null, timezone?: string|null, locale?: string|null} $data */
        $data = $request->validated();
        $workspace = $create->handle($user, $data);

        $member = $this->context->runAs($workspace, fn () => WorkspaceMember::query()->where('user_id', $user->id)->with(['workspace', 'role'])->firstOrFail());

        return (new WorkspaceResource($member))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): WorkspaceResource
    {
        $this->context->authorize('tenancy.view');

        return new WorkspaceResource($this->member($request, $id));
    }

    public function update(UpdateWorkspaceRequest $request, string $id, UpdateWorkspace $update): WorkspaceResource
    {
        $this->context->authorize('tenancy.manage');
        $member = $this->member($request, $id);
        /** @var array{persona?: string, name?: string, country?: string, timezone?: string, locale?: string, budget_mode?: string} $data */
        $data = $request->validated();
        $update->handle($member->workspace, $data);

        return new WorkspaceResource($member);
    }

    public function destroy(Request $request, string $id, DeleteWorkspace $delete): Response
    {
        $this->context->authorize('tenancy.delete');
        $delete->handle($this->member($request, $id)->workspace, now()->addDays((int) config('product.deletion_days')));

        return response()->noContent();
    }

    /**
     * The workspace always comes from the header (CLAUDE.md rule 1). The id in the path only has to name the same
     * one; any other id is not found.
     */
    private function member(Request $request, string $id): WorkspaceMember
    {
        $member = $request->attributes->get('tenancy.member');
        if (! $member instanceof WorkspaceMember || $member->workspace_id !== $id) {
            throw ApiException::notFound();
        }

        return $member;
    }
}
