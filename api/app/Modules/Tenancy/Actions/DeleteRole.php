<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\Delegation;
use Illuminate\Support\Facades\DB;

/** Deletes a custom role nobody holds any more. */
final class DeleteRole
{
    public function __construct(private readonly Delegation $delegation, private readonly ActivityLogger $activity) {}

    public function handle(Role $role): void
    {
        if ($role->is_system) {
            throw ApiException::unprocessable('system_role_is_fixed', __('tenancy::errors.system_role_is_fixed'));
        }
        $this->delegation->ensureCovers($role);
        if (WorkspaceMember::query()->where('role_id', $role->id)->exists()) {
            throw ApiException::conflict('role_in_use', __('tenancy::errors.role_in_use'));
        }

        DB::transaction(function () use ($role): void {
            $this->activity->record('role.deleted', $role, ['name' => $role->name]);
            $role->delete();
        });
    }
}
