<?php

namespace App\Modules\Entitlements\Testing;

use App\Modules\Entitlements\Actions\SubscribeWorkspace;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Str;

/**
 * Test helpers for every module's tests: a new workspace has only the core modules on, so the tests of a module
 * that can be switched off start with `Features::enable($workspace, '<key>')`.
 */
final class Features
{
    /** Switches modules on for a workspace, as its owner would, together with what they require. */
    public static function enable(Workspace $workspace, string ...$moduleKeys): void
    {
        Tenants::within($workspace, function () use ($moduleKeys): void {
            foreach ($moduleKeys as $key) {
                app(SwitchModule::class)->enable($key);
            }
        }, $workspace->owner);
    }

    public static function disable(Workspace $workspace, string ...$moduleKeys): void
    {
        Tenants::within($workspace, function () use ($moduleKeys): void {
            foreach ($moduleKeys as $key) {
                app(SwitchModule::class)->disable($key);
            }
        }, $workspace->owner);
    }

    /**
     * Puts the workspace on a new plan with these modules and limits.
     *
     * @param  list<string>  $modules  module keys, or `['*']` for all of them
     * @param  array<string, int|null>  $limits  per metric; a metric left out is not limited
     */
    public static function plan(Workspace $workspace, array $modules = [Plan::ALL_MODULES], array $limits = []): Plan
    {
        $plan = Plan::query()->create(['key' => 'test_'.Str::lower(Str::random(8)), 'name' => 'Test plan', 'modules' => $modules, 'limits' => $limits]);
        Tenants::within($workspace, fn () => app(SubscribeWorkspace::class)->handle($plan), $workspace->owner);

        return $plan;
    }

    /** Adds manifests beside the real modules for the running test, for tests that need modules that do not exist. */
    public static function register(Manifest ...$manifests): void
    {
        app()->instance(ModuleRegistry::class, new ModuleRegistry([...array_values(app(ModuleRegistry::class)->all()), ...$manifests]));
        app()->forgetInstance(WorkspaceEntitlements::class);
    }
}
