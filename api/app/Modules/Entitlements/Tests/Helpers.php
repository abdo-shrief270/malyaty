<?php

use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;

/**
 * Feature modules that exist only for these tests. They take the place of the real feature modules, so that what a test
 * expects (the whole navigation, every widget) does not change with each module that is built:
 *
 *   fx_home      core: always on
 *   fx_ledger    can be switched on and off
 *   fx_projects  requires fx_ledger
 *   fx_invoices  requires fx_projects (so fx_ledger through it)
 *   fx_custody   business workspaces only
 */
function registerFixtureModules(): void
{
    $manifest = fn (array $data): Manifest => Manifest::fromArray($data, __DIR__, 'App\\Modules\\Entitlements\\Tests');

    $platform = array_filter(app(ModuleRegistry::class)->all(), fn (Manifest $module) => $module->system);
    app()->instance(ModuleRegistry::class, new ModuleRegistry($platform));

    Features::register(
        $manifest([
            'key' => 'fx_home',
            'core' => true,
            'permissions' => ['fx_home.view', 'fx_home.create'],
            'nav' => [['key' => 'home', 'route' => '/app', 'icon' => 'home', 'order' => 1, 'permission' => null]],
            'widgets' => [['key' => 'balance', 'size' => 'lg', 'permission' => 'fx_home.view']],
            'quick_actions' => ['home.add'],
        ]),
        $manifest([
            'key' => 'fx_ledger',
            'permissions' => ['fx_ledger.view', 'fx_ledger.create', 'fx_ledger.manage'],
            'nav' => [['key' => 'ledger', 'route' => '/app/ledger', 'icon' => 'book', 'order' => 20, 'permission' => 'fx_ledger.view']],
            'widgets' => [
                ['key' => 'ledger_total', 'size' => 'md', 'permission' => 'fx_ledger.view'],
                ['key' => 'ledger_settings', 'size' => 'sm', 'permission' => 'fx_ledger.manage'],
            ],
            'quick_actions' => ['ledger.add'],
            'fields' => ['transaction.ledger'],
        ]),
        $manifest([
            'key' => 'fx_projects',
            'requires' => ['fx_ledger'],
            'permissions' => ['fx_projects.view', 'fx_projects.create'],
            'nav' => [['key' => 'projects', 'route' => '/app/projects', 'icon' => 'folder', 'order' => 10, 'permission' => 'fx_projects.view']],
            'widgets' => [['key' => 'projects_open', 'size' => 'sm', 'permission' => 'fx_projects.view']],
            'quick_actions' => ['project.add'],
            'fields' => ['transaction.project'],
        ]),
        $manifest([
            'key' => 'fx_invoices',
            'requires' => ['fx_projects'],
            'permissions' => ['fx_invoices.view'],
            'nav' => [['key' => 'invoices', 'route' => '/app/invoices', 'icon' => 'receipt', 'order' => 30, 'permission' => 'fx_invoices.view']],
        ]),
        $manifest([
            'key' => 'fx_custody',
            'workspace_types' => ['business'],
            'permissions' => ['fx_custody.view'],
            'nav' => [['key' => 'custody', 'route' => '/app/custody', 'icon' => 'wallet', 'order' => 40, 'permission' => 'fx_custody.view']],
            'fields' => ['transaction.custody'],
        ]),
    );
}

/**
 * The fixture modules of a `GET /modules` answer, by key.
 *
 * @param  list<array<string, mixed>>  $modules
 * @return array<string, array<string, mixed>>
 */
function fixtureModules(array $modules): array
{
    return array_filter(array_column($modules, null, 'key'), fn (string $key) => str_starts_with($key, 'fx_'), ARRAY_FILTER_USE_KEY);
}
