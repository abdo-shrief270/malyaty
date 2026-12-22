<?php

namespace App\Modules\Tenancy\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Role;

/**
 * Nobody hands out more than they hold. Managing the members and roles of a workspace (`tenancy.manage`) lets a
 * member give, change or take away only roles whose permission keys are all among their own. Without this, anybody
 * who manages members could make themself or a friend an admin.
 *
 * Code that runs without an acting member (a console command, a system job) is not limited.
 */
final class Delegation
{
    public function __construct(private readonly WorkspaceContext $context, private readonly PermissionResolver $permissions) {}

    /**
     * @param  list<string>  $permissionKeys
     *
     * @throws ApiException `403 cannot_grant_more`, with the keys the member lacks in `details.permissions`
     */
    public function ensureHolds(array $permissionKeys): void
    {
        if ($this->context->userId() === null) {
            return;
        }

        $missing = array_values(array_diff($permissionKeys, $this->context->permissions()));
        if ($missing !== []) {
            throw ApiException::forbidden('cannot_grant_more', __('tenancy::errors.cannot_grant_more'), ['permissions' => $missing]);
        }
    }

    /** The acting member holds everything this role gives. */
    public function ensureCovers(Role $role): void
    {
        $this->ensureHolds($this->permissions->for($role));
    }

    /** A member does not change the role they hold themself. */
    public function ensureNotOwnRole(Role $role): void
    {
        if ($this->context->userId() !== null && $this->context->role() === $role->key) {
            throw ApiException::unprocessable('cannot_change_self', __('tenancy::errors.cannot_change_self'));
        }
    }
}
