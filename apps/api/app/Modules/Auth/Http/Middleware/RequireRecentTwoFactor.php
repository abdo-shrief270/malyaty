<?php

namespace App\Modules\Auth\Http\Middleware;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\TwoFactor;
use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `two-factor.recent`, for sensitive actions (export, deletion, token creation): a user with
 * two-factor authentication must have proved the second factor in the last minutes, at sign-in or through
 * POST /auth/2fa/challenge. Otherwise the answer is `403 two_factor_required`. Users without two-factor pass.
 */
final class RequireRecentTwoFactor
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasTwoFactorEnabled() && ! $this->twoFactor->wasRecent($request, $user)) {
            throw ApiException::forbidden('two_factor_required', __('auth::errors.two_factor_required'));
        }

        return $next($request);
    }
}
