<?php

namespace App\Modules\Kernel;

use App\Modules\Kernel\Console\ContractsCheckCommand;
use App\Modules\Kernel\Console\ContractsMergeCommand;
use App\Modules\Kernel\Contracts\ContractRepository;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Entitlements\Unlimited;
use App\Modules\Kernel\Http\Middleware\EnsureModuleEnabled;
use App\Modules\Kernel\Http\Middleware\Idempotent;
use App\Modules\Kernel\Http\Middleware\RejectMalformedBody;
use App\Modules\Kernel\Http\Middleware\RejectMalformedQuery;
use App\Modules\Kernel\Http\Middleware\SetLocale;
use App\Modules\Kernel\Idempotency\IdempotencyKey;
use App\Modules\Kernel\Modules\ModuleLoader;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\ApiAssertions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The Kernel: discovers every module under app/Modules and loads its routes, migrations, translations, policies
 * and providers, so adding a module never means editing a shared file (CLAUDE.md, "Module anatomy").
 */
final class KernelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class, fn () => ModuleRegistry::discover(app_path('Modules')));

        $this->app->scoped(WorkspaceContext::class, fn () => new WorkspaceContext(fn () => DB::connection()));

        $this->app->singleton(ContractRepository::class, fn () => new ContractRepository(
            (string) config('kernel.contracts_path', base_path('../../packages/contracts/openapi')),
        ));

        $this->app->singleton(Unlimited::class);
        $this->app->bindIf(ModuleGate::class, Unlimited::class);
        $this->app->bindIf(Quota::class, Unlimited::class);

        foreach ($this->app->make(ModuleRegistry::class)->all() as $module) {
            foreach ($module->providers as $provider) {
                $this->app->register($provider);
            }
        }
    }

    public function boot(Router $router): void
    {
        // setLocale() overwrites app.locale, so the default the requests fall back to is kept apart.
        config(['kernel.default_locale' => config('kernel.default_locale') ?? config('app.locale')]);

        $this->loadTranslationsFrom(__DIR__.'/lang', 'kernel');
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');

        $this->registerMiddleware($router);
        $this->loadModules();
        $this->guessModulePolicies();

        if ($this->app->runningInConsole()) {
            $this->commands([ContractsCheckCommand::class, ContractsMergeCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('model:prune', ['--model' => [IdempotencyKey::class]])->daily();
            });
        }

        if ($this->app->runningUnitTests()) {
            ApiAssertions::register();
        }
    }

    private function registerMiddleware(Router $router): void
    {
        $kernel = $this->app->make(HttpKernel::class);

        // Global, so an unknown route is answered in the request language too.
        $kernel->pushMiddleware(SetLocale::class);

        $router->aliasMiddleware('module', EnsureModuleEnabled::class);
        $router->aliasMiddleware('idempotent', Idempotent::class);

        // Every API route. Placed before the route bindings, so it runs after authentication and the workspace check.
        foreach ([RejectMalformedQuery::class, RejectMalformedBody::class] as $middleware) {
            $kernel->appendMiddlewareToGroup('api', $middleware);
            $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, $middleware);
        }

        // Both read the bound workspace, so they run after the middleware that binds it and before route bindings.
        $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, EnsureModuleEnabled::class);
        $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, Idempotent::class);
    }

    private function loadModules(): void
    {
        $loader = $this->app->make(ModuleLoader::class);

        foreach ($this->app->make(ModuleRegistry::class)->all() as $module) {
            $loader->load($module);
        }
    }

    /** `App\Modules\X\Models\Thing` is guarded by `App\Modules\X\Policies\ThingPolicy`. */
    private function guessModulePolicies(): void
    {
        Gate::guessPolicyNamesUsing(function (string $model): array {
            if (preg_match('/^(.+)\\\\Models\\\\([^\\\\]+)$/', $model, $match) === 1) {
                return [$match[1].'\\Policies\\'.$match[2].'Policy'];
            }

            return ['App\\Policies\\'.class_basename($model).'Policy'];
        });
    }
}
