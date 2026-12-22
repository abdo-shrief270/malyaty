<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;

/**
 * The super-admin stops acting as a user: the stop is written to the audit trail and the session is the admin's
 * again. When the admin is no longer a super-admin, or was suspended meanwhile, there is nobody to give the session
 * back to and it is signed out instead.
 */
final class StopImpersonation
{
    /** The session is the admin's again. */
    public const string ADMIN = 'admin';

    /** Nobody is signed in any more. */
    public const string SIGNED_OUT = 'signed_out';

    public function __construct(private readonly ImpersonationSession $sessions, private readonly CloseImpersonation $close) {}

    /** @return string self::ADMIN or self::SIGNED_OUT */
    public function handle(Request $request): string
    {
        $impersonation = $this->sessions->current($request)
            ?? throw ApiException::make(404, 'not_impersonating', __('admin::errors.not_impersonating'));

        $this->close->handle($impersonation, Impersonation::STOPPED);

        $admin = User::query()->find($impersonation->admin_id);
        if ($admin === null || ! SuperAdmins::isActive($admin)) {
            $this->sessions->signOut($request);

            return self::SIGNED_OUT;
        }

        $this->sessions->giveBack($request, $admin);

        return self::ADMIN;
    }
}
