<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\ChangeWorkspacePlan;
use App\Modules\Admin\Actions\CloseWorkspace;
use App\Modules\Admin\Actions\GiveAllowance;
use App\Modules\Admin\Actions\RemoveAllowance;
use App\Modules\Admin\Actions\RestoreWorkspace;
use App\Modules\Admin\Actions\SwitchWorkspaceModule;
use App\Modules\Admin\Http\Requests\ChangeWorkspacePlanRequest;
use App\Modules\Admin\Http\Requests\GiveAllowanceRequest;
use App\Modules\Admin\Http\Requests\ListWorkspacesRequest;
use App\Modules\Admin\Http\Requests\ReasonRequest;
use App\Modules\Admin\Http\Requests\SwitchWorkspaceModuleRequest;
use App\Modules\Admin\Http\Resources\AdminWorkspaceResource;
use App\Modules\Admin\Support\NearLimit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Admin\Support\WorkspaceList;
use App\Modules\Admin\Support\WorkspaceOverview;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Workspaces as the platform sees them. These are not tenant routes: the workspace is named by the path because
 * the admin is not a member of it, and every read and change of its data goes through Support\Platform.
 */
final class WorkspaceController
{
    public function __construct(private readonly Platform $platform, private readonly WorkspaceOverview $overview) {}

    public function index(ListWorkspacesRequest $request, WorkspaceList $workspaces): JsonResponse
    {
        // The list spans workspaces: built, run and shaped with tenancy off, and nothing is written.
        return $this->platform->across(
            fn (): JsonResponse => CursorPage::respond($workspaces->query($request->filters()), $request, AdminWorkspaceResource::class),
        );
    }

    /** How many workspaces will soon need more than they have, for the overview. The list names them: `filter[near_limit]=1`. */
    public function nearLimit(NearLimit $nearLimit): JsonResponse
    {
        return new JsonResponse(['data' => $nearLimit->counts()]);
    }

    public function show(string $id): AdminWorkspaceResource
    {
        return $this->detail($this->workspace($id));
    }

    public function changePlan(ChangeWorkspacePlanRequest $request, string $id, ChangeWorkspacePlan $change): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $changed = $change->handle($this->admin($request), $workspace, Plan::query()->findOrFail($request->string('plan_id')->toString()));

        return $this->detail($workspace)->additional(['meta' => ['changed' => $changed]]);
    }

    public function switchModule(SwitchWorkspaceModuleRequest $request, string $id, string $key, SwitchWorkspaceModule $switch): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $changed = $switch->handle($this->admin($request), $workspace, $key, $request->boolean('enabled'));

        return $this->detail($workspace)->additional(['meta' => ['changed' => $changed]]);
    }

    public function giveAllowance(GiveAllowanceRequest $request, string $id, string $metric, GiveAllowance $give): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $until = $request->input('until');
        $give->handle($this->admin($request), $workspace, $metric, $request->integer('amount'), is_string($until) ? $until : null, $request->string('reason')->toString());

        return $this->detail($workspace);
    }

    public function removeAllowance(Request $request, string $id, string $metric, RemoveAllowance $remove): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $remove->handle($this->admin($request), $workspace, $metric);

        return $this->detail($workspace);
    }

    public function close(ReasonRequest $request, string $id, CloseWorkspace $close): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $close->handle($this->admin($request), $workspace, $request->reason());

        return $this->detail($workspace);
    }

    public function restore(Request $request, string $id, RestoreWorkspace $restore): AdminWorkspaceResource
    {
        $workspace = $this->workspace($id);
        $restore->handle($this->admin($request), $workspace);

        return $this->detail($workspace);
    }

    /** Closed workspaces are found too. `workspaces` itself is not a tenant table. */
    private function workspace(string $id): Workspace
    {
        return Workspace::withTrashed()->with(['owner' => fn ($owner) => $owner->withTrashed()])->findOrFail($id);
    }

    private function detail(Workspace $workspace): AdminWorkspaceResource
    {
        return (new AdminWorkspaceResource($workspace))->withOverview($this->overview->of($workspace));
    }

    private function admin(Request $request): User
    {
        /** @var User $admin */
        $admin = $request->user();

        return $admin;
    }
}
