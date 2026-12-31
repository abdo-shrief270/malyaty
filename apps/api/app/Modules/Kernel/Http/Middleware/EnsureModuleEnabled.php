<?php

namespace App\Modules\Kernel\Http\Middleware;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `403 module_disabled` for a route of a module the workspace has switched off (docs/03-api.md), and `503 module_paused`
 * while a super-admin has stopped a module that is on, for everybody. The module loader
 * puts it on every route of a module that can be switched off, so no module has to remember it. Routes without a
 * workspace (public endpoints that find their workspace by a token) pass and check for themselves.
 */
final class EnsureModuleEnabled
{
    public function __construct(private readonly WorkspaceContext $workspace, private readonly ModuleGate $modules) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $module): Response
    {
        if ($this->workspace->isBound()) {
            if (! $this->modules->enabled($module)) {
                throw ApiException::forbidden('module_disabled', details: ['module' => $module]);
            }
            $paused = $this->modules->pausedMessage($module);
            if ($paused !== null) {
                throw ApiException::make(503, 'module_paused', $paused, ['module' => $module, 'message' => $paused]);
            }
        }

        return $next($request);
    }
}
