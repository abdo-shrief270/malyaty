<?php

namespace App\Modules\Analytics\Http\Middleware;

use App\Modules\Admin\Http\Middleware\GuardImpersonation;
use App\Modules\Analytics\Actions\RecordUse;
use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * On every API route, after the answer is sent: whoever made a request that worked used the app today, and with a change
 * on a route of a feature module they used that module. Reading says nothing about a module, because the home page reads
 * from many; the clients tell which screen was opened (POST /events).
 *
 * Nothing is written for a super-admin who acts as the user, nor for the panel: who runs the product does not use it there.
 */
final class RecordUseOfRequest
{
    public function __construct(
        private readonly RecordUse $record,
        private readonly ModuleRegistry $modules,
        private readonly ImpersonationContext $impersonation,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // The header is there from the answer that starts it on, the context until the one that ends it.
        $isSupport = $this->impersonation->impersonatorId() !== null || $response->headers->has(GuardImpersonation::HEADER);
        if ($isSupport || $request->is('api/v1/admin', 'api/v1/admin/*') || $response->getStatusCode() >= 400) {
            return;
        }

        // Counting never gets in the way of what is counted.
        try {
            $user = $request->user();
            if ($user instanceof User) {
                $this->record->handle($user->id, [['name' => ProductEvent::APP_USED], ...$this->moduleUse($request)]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<array{name: string, workspace_id: string, module: string}>
     */
    private function moduleUse(Request $request): array
    {
        $member = $request->attributes->get('tenancy.member');
        $route = $request->route();
        if ($request->isMethodSafe() || ! $member instanceof WorkspaceMember || ! $route instanceof Route) {
            return [];
        }

        $controller = (string) $route->getControllerClass();
        foreach ($this->modules->features() as $key => $manifest) {
            if (str_starts_with($controller, $manifest->namespace.'\\')) {
                return [['name' => ProductEvent::MODULE_USED, 'workspace_id' => $member->workspace_id, 'module' => $key]];
            }
        }

        return [];
    }
}
