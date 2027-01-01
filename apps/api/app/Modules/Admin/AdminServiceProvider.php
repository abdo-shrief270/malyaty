<?php

namespace App\Modules\Admin;

use App\Modules\Admin\Console\CloseExpiredImpersonationsCommand;
use App\Modules\Admin\Console\GrantSuperAdminCommand;
use App\Modules\Admin\Console\RevokeSuperAdminCommand;
use App\Modules\Admin\Http\Middleware\EnsureSuperAdmin;
use App\Modules\Admin\Http\Middleware\GuardImpersonation;
use App\Modules\Admin\Support\PanelSections;
use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Auth\Http\Middleware\RequireRecentTwoFactor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class AdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PanelSections::class);

        // Per request: the plans are read once for a whole list of workspaces.
        $this->app->scoped(PlanDirectory::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('admin', EnsureSuperAdmin::class);

        $this->guardImpersonatedSessions();
        $this->exposeImpersonationHeaders();

        if ($this->app->runningInConsole()) {
            $this->commands([GrantSuperAdminCommand::class, RevokeSuperAdminCommand::class, CloseExpiredImpersonationsCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('admin:close-expired-impersonations')->everyFiveMinutes()->withoutOverlapping();
            });
        }
    }

    /**
     * A session in which a super-admin acts as a user is watched on every API route, whichever module owns it.
     * Placed once every provider has booted, because the order is relative to the Auth module's middleware:
     * the impersonation guard runs once the session is open and right before authentication, so a session that can
     * no longer be the user's (the time is up, the user was suspended) always ends with the same answer, and the
     * refusals of everything behind it carry the impersonation headers; the admin gate runs before the check of the recent second factor, so somebody who is
     * not a super-admin is told that and nothing else.
     */
    private function guardImpersonatedSessions(): void
    {
        $this->app->booted(function (): void {
            $kernel = $this->app->make(HttpKernel::class);

            $kernel->appendMiddlewareToGroup('api', GuardImpersonation::class);
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, GuardImpersonation::class);
            $kernel->addToMiddlewarePriorityBefore(RequireRecentTwoFactor::class, EnsureSuperAdmin::class);
        });
    }

    /** The web app runs on another origin: without this its JavaScript could not read the headers. */
    private function exposeImpersonationHeaders(): void
    {
        config(['cors.exposed_headers' => array_values(array_unique([
            ...(array) config('cors.exposed_headers', []),
            GuardImpersonation::HEADER,
            GuardImpersonation::EXPIRES_HEADER,
            GuardImpersonation::ENDED_HEADER,
        ]))]);
    }
}
