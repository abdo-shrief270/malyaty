<?php

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Actions\CloseImpersonation;
use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Auth\Http\Middleware\RequireRecentTwoFactor;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Errors\ErrorResponse;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every API route of every module, right before authentication. It only acts on a browser session that a
 * super-admin turned into a user's (Support\ImpersonationSession); every other request passes untouched.
 *
 * - Past the time limit, or when the session can no longer be that user's, the impersonation ends and the session
 *   is signed out: `401 impersonation_expired`.
 * - Sensitive actions are refused with `403 impersonation_forbidden`: every change outside a workspace that
 *   `admin.impersonation.allowed` does not name, every route that asks for a recent second factor, handing a
 *   workspace over, and the routes in `admin.impersonation.refused`.
 * - Every answer says that the session is impersonated, in two headers the web app can read:
 *   `X-Impersonation: active` and `X-Impersonation-Expires-At: <UTC time>`.
 */
final class GuardImpersonation
{
    public const string HEADER = 'X-Impersonation';

    public const string EXPIRES_HEADER = 'X-Impersonation-Expires-At';

    /** On the answer of DELETE /impersonation: who the session belongs to now. */
    public const string ENDED_HEADER = 'X-Impersonation-Ended';

    /** The session is the admin's again. */
    public const string ENDED_ADMIN = 'admin';

    /** Nobody is signed in any more. */
    public const string ENDED_SIGNED_OUT = 'signed_out';

    /**
     * The request attribute that says who really acts: `{ id, admin_id, user_id, expires_at }`. For code that wants
     * to record it without knowing this module.
     */
    public const string ATTRIBUTE = 'impersonation';

    public function __construct(private readonly ImpersonationSession $sessions, private readonly CloseImpersonation $close) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->sessions->isMarked($request)) {
            $response = $next($request);

            // The request itself started an impersonation: its answer is the first to say so.
            $started = $this->sessions->marked($request);

            return $started === null ? $response : $this->announce($response, $started);
        }

        $impersonation = $this->sessions->current($request);
        if ($impersonation === null) {
            $stale = $this->sessions->marked($request);
            $expired = $stale === null || $stale->expires_at->isPast();
            if ($stale !== null) {
                $this->close->handle($stale, $expired ? Impersonation::EXPIRED : Impersonation::SESSION_ENDED);
            }
            $this->sessions->signOut($request);

            // The admin asked to stop, but the session cannot go back to them: it ended, and nobody is signed in.
            if (! $expired && $request->isMethod('DELETE') && $request->is('api/v1/impersonation')) {
                return response()->noContent()->header(self::ENDED_HEADER, self::ENDED_SIGNED_OUT);
            }

            throw ApiException::make(401, 'impersonation_expired', __('admin::errors.impersonation_expired'));
        }

        // Signing out ends it too. Answered here, so the user's own sign-out (which also ends their "remember me"
        // everywhere) never runs for somebody who only acted as them.
        if ($request->isMethod('POST') && $request->is('api/v1/auth/logout')) {
            $this->close->handle($impersonation, Impersonation::SESSION_ENDED);
            $this->sessions->signOut($request);

            return response()->noContent();
        }

        $request->attributes->set(self::ATTRIBUTE, [
            'id' => $impersonation->id,
            'admin_id' => $impersonation->admin_id,
            'user_id' => $impersonation->user_id,
            'expires_at' => $impersonation->expires_at->toIso8601ZuluString(),
        ]);

        $response = $this->refuses($request)
            ? ErrorResponse::from(ApiException::forbidden('impersonation_forbidden', __('admin::errors.impersonation_forbidden')))
            : $next($request);

        if (! $this->sessions->isMarked($request)) {
            // The request ended the session: the admin stopped, or the user signed this session out meanwhile.
            $this->close->handle($impersonation, Impersonation::SESSION_ENDED);

            return $response;
        }

        return $this->announce($response, $impersonation);
    }

    private function announce(Response $response, Impersonation $impersonation): Response
    {
        $response->headers->set(self::HEADER, 'active');
        $response->headers->set(self::EXPIRES_HEADER, $impersonation->expires_at->toIso8601ZuluString());

        return $response;
    }

    private function refuses(Request $request): bool
    {
        if ($this->listed($request, 'refused')) {
            return true;
        }

        $middleware = $request->route()?->gatherMiddleware() ?? [];

        // Whatever a module guards with a recent second factor (export, deletion, token creation) is sensitive.
        if (array_intersect(['two-factor.recent', RequireRecentTwoFactor::class], $middleware) !== []) {
            return true;
        }

        // Outside a workspace a change touches the user's own account: refused unless it is known to be harmless.
        $insideWorkspace = array_intersect(['tenant', 'workspace', ResolveWorkspace::class], $middleware) !== [];
        if (! $insideWorkspace && ! $request->isMethodSafe() && ! $this->listed($request, 'allowed')) {
            return true;
        }

        return $this->handsWorkspaceOver($request);
    }

    /** Whether `admin.impersonation.<list>` names the request, as `[method, path]`. */
    private function listed(Request $request, string $list): bool
    {
        /** @var list<array{0: string, 1: string}> $entries */
        $entries = (array) config('admin.impersonation.'.$list, []);

        return array_any($entries, fn (array $entry): bool => ($entry[0] === '*' || $request->isMethod($entry[0])) && $request->is('api/v1/'.$entry[1]));
    }

    /** Giving a member the owner role hands the workspace over: as final as deleting it. */
    private function handsWorkspaceOver(Request $request): bool
    {
        $roleId = $request->input('role_id');

        return $request->isMethod('PATCH') && $request->is('api/v1/members/*') && is_string($roleId)
            && Role::system(Role::OWNER)->id === $roleId;
    }
}
