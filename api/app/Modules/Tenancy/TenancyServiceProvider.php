<?php

namespace App\Modules\Tenancy;

use App\Modules\Kernel\Http\Middleware\EnsureModuleEnabled;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Support\WorkspaceLookup;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WorkspaceResolver::class, WorkspaceLookup::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('workspace', ResolveWorkspace::class);
        // What every tenant route of every module carries: a signed-in user who is a member of the workspace in
        // the X-Workspace-Id header.
        $router->middlewareGroup('tenant', ['auth:sanctum', 'workspace']);

        // The workspace is bound after authentication and before anything that reads it.
        $this->app->make(HttpKernel::class)->addToMiddlewarePriorityBefore(EnsureModuleEnabled::class, ResolveWorkspace::class);

        // `$user->can('accounts.view')`, `can:` route middleware and `Gate::authorize()` answer permission keys from
        // the acting member's role. Other abilities fall through to the policies.
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! isset($this->app->make(ModuleRegistry::class)->permissions()[$ability])) {
                return null;
            }

            return $this->app->make(WorkspaceContext::class)->can($ability);
        });
    }
}
