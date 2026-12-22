<?php

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `admin`, on every `/api/v1/admin/*` route after `auth:sanctum`:
 *
 * - the request comes from a signed-in browser session. A device token or an API token is refused, whoever it
 *   belongs to: a panel that can close workspaces is not driven by a long-lived token;
 * - the user is a super-admin and is not suspended. Everybody else: `403 admin_forbidden`;
 * - where `admin.require_two_factor` is on, the super-admin has two-factor authentication. Otherwise
 *   `403 admin_two_factor_setup_required`, which sends them to the security page.
 *
 * Routes that change something also carry the Auth module's `two-factor.recent`.
 */
final class EnsureSuperAdmin
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Sanctum marks a user it found through the cookie session with a transient token.
        $fromSession = $user instanceof User && $request->hasSession() && $user->currentAccessToken() instanceof TransientToken;

        if (! $user instanceof User || ! $fromSession || ! SuperAdmins::isActive($user)) {
            throw ApiException::forbidden('admin_forbidden', __('admin::errors.admin_forbidden'));
        }

        if (SuperAdmins::twoFactorRequired() && ! $user->hasTwoFactorEnabled()) {
            throw ApiException::forbidden('admin_two_factor_setup_required', __('admin::errors.admin_two_factor_setup_required'));
        }

        return $next($request);
    }
}
