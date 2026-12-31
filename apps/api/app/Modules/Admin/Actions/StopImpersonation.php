<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;

/**
 * The super-admin stops acting as a user: the stop is written to the audit trail and the session is the admin's
 * again. A session that cannot go back to the admin (no longer a super-admin, suspended, signed out meanwhile) never
 * gets here: the guard on every API route ended it already (Http\Middleware\GuardImpersonation).
 */
final class StopImpersonation
{
    public function __construct(private readonly ImpersonationSession $sessions, private readonly CloseImpersonation $close) {}

    public function handle(Request $request): void
    {
        $impersonation = $this->sessions->current($request)
            ?? throw ApiException::make(404, 'not_impersonating', __('admin::errors.not_impersonating'));
        $admin = User::query()->findOrFail($impersonation->admin_id);

        $this->close->handle($impersonation, Impersonation::STOPPED);
        $this->sessions->giveBack($request, $impersonation, $admin);
    }
}
