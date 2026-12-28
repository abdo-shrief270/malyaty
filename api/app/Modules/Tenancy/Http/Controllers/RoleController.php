<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Actions\DeleteRole;
use App\Modules\Tenancy\Actions\SaveRole;
use App\Modules\Tenancy\Http\Requests\SaveRoleRequest;
use App\Modules\Tenancy\Http\Resources\RoleResource;
use App\Modules\Tenancy\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class RoleController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /** The four system roles first, then the workspace's own. A short list, so it is not paged. */
    public function index(): AnonymousResourceCollection
    {
        $this->context->authorize('tenancy.view');

        $order = array_flip(Role::SYSTEM);

        return RoleResource::collection(
            Role::query()->with('permissions')->get()
                ->sortBy(fn (Role $role) => $role->is_system ? sprintf('0%d', $order[$role->key] ?? 9) : '1'.mb_strtolower($role->name))
                ->values(),
        );
    }

    public function show(string $id): RoleResource
    {
        $this->context->authorize('tenancy.view');

        return new RoleResource(Role::query()->with('permissions')->findOrFail($id));
    }

    public function store(SaveRoleRequest $request, SaveRole $save): JsonResponse
    {
        $this->context->authorize('tenancy.manage');

        $role = $save->handle(null, $request->string('name')->toString(), $request->permissionKeys() ?? []);

        return (new RoleResource($role))->response()->setStatusCode(201);
    }

    public function update(SaveRoleRequest $request, string $id, SaveRole $save): RoleResource
    {
        $this->context->authorize('tenancy.manage');

        $role = Role::query()->findOrFail($id);
        $name = $request->filled('name') ? $request->string('name')->toString() : null;

        return new RoleResource($save->handle($role, $name, $request->permissionKeys()));
    }

    public function destroy(string $id, DeleteRole $delete): Response
    {
        $this->context->authorize('tenancy.manage');
        $delete->handle(Role::query()->findOrFail($id));

        return response()->noContent();
    }

    /** Every permission key there is, for the role editor. */
    public function permissions(ModuleRegistry $modules): JsonResponse
    {
        $this->context->authorize('tenancy.view');

        $ownerOnly = $modules->ownerOnlyPermissions();
        $data = [];
        foreach ($modules->permissions() as $key => $module) {
            $data[] = [
                'key' => $key,
                'module' => $module,
                'action' => substr($key, (int) strrpos($key, '.') + 1),
                'owner_only' => in_array($key, $ownerOnly, true),
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
