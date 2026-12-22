<?php

namespace App\Modules\Kernel\Modules;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Routing\Router;
use Illuminate\View\Factory as ViewFactory;

/**
 * Loads one module's routes, migrations, translations and views from its folder (CLAUDE.md, "Module anatomy").
 *
 * Routes are served under `/api/v1` with the `api` middleware group. A module that can be switched off also gets
 * `module:<key>`, which answers `403 module_disabled` while the workspace has it off.
 */
final class ModuleLoader
{
    public function __construct(private readonly Application $app, private readonly Router $router) {}

    public function load(Manifest $module): void
    {
        if (is_dir($module->path.'/database/migrations')) {
            $path = $module->path.'/database/migrations';
            $this->app->afterResolving('migrator', fn (Migrator $migrator) => $migrator->path($path));
            if ($this->app->resolved('migrator')) {
                $this->app->make('migrator')->path($path);
            }
        }

        if (is_dir($module->path.'/lang')) {
            $path = $module->path.'/lang';
            $this->app->afterResolving('translator', fn (Translator $translator) => $translator->addNamespace($module->key, $path));
            if ($this->app->resolved('translator')) {
                $this->app->make('translator')->addNamespace($module->key, $path);
            }
        }

        if (is_dir($module->path.'/resources/views')) {
            // Email and PDF templates, used as `<key>::<view>`.
            $path = $module->path.'/resources/views';
            $this->app->afterResolving('view', fn (ViewFactory $view) => $view->addNamespace($module->key, $path));
            if ($this->app->resolved('view')) {
                $this->app->make('view')->addNamespace($module->key, $path);
            }
        }

        if (is_file($module->path.'/routes/api.php') && ! $this->app->routesAreCached()) {
            $this->router->prefix('api/v1')
                ->middleware($module->alwaysOn() ? ['api'] : ['api', 'module:'.$module->key])
                ->group($module->path.'/routes/api.php');
        }
    }
}
